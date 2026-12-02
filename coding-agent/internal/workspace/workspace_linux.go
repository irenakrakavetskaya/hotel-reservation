//go:build linux

package workspace

import (
	"bytes"
	"context"
	"errors"
	"fmt"
	"io"
	"os"
	"os/exec"
	"path"
	"path/filepath"
	"regexp"
	"strings"
	"time"
	"unicode"
	"unicode/utf8"

	"golang.org/x/sys/unix"
)

const MaxFile = 128 * 1024
const MaxOutput = 64 * 1024

var secret = regexp.MustCompile(`(?i)(-----BEGIN [A-Z ]*PRIVATE KEY-----|github_pat_[a-z0-9_]{20,}|gh[opusr]_[a-z0-9]{20,}|sk-[a-z0-9_-]{20,}|(password|secret|token|api[_-]?key)\s*[:=]\s*["']?[^"'\s]{8,})`)

type Workspace struct {
	dir  *os.File
	root string
}

func Open(root string) (*Workspace, error) {
	root, err := filepath.Abs(root)
	if err != nil {
		return nil, err
	}
	f, err := os.Open(root)
	if err != nil {
		return nil, err
	}
	info, err := f.Stat()
	if err != nil || !info.IsDir() {
		f.Close()
		return nil, errors.New("workspace root is not a directory")
	}
	return &Workspace{dir: f, root: root}, nil
}

func (w *Workspace) Close() error { return w.dir.Close() }
func (w *Workspace) Root() string { return w.root }

func Clean(name string) (string, error) {
	if name == "" || strings.ContainsAny(name, "\\\x00") || !safeCharacters(name, false) || path.IsAbs(name) || path.Clean(name) != name || name == "." || name == ".." || strings.HasPrefix(name, "../") {
		return "", errors.New("invalid relative path")
	}
	for _, part := range strings.Split(name, "/") {
		p := strings.ToLower(part)
		if p == ".git" || p == ".env" || strings.HasPrefix(p, ".env.") || p == ".ssh" || p == ".aws" || p == ".kube" || p == ".gnupg" || p == ".npmrc" || p == ".netrc" || p == "auth.json" || p == "node_modules" || p == "vendor" || p == "var" || p == ".next" || p == "logs" || strings.Contains(p, "credential") || strings.Contains(p, "secret") || p == "jwt" || strings.HasSuffix(p, ".pem") || strings.HasSuffix(p, ".key") || strings.HasSuffix(p, ".p12") || strings.HasSuffix(p, ".pfx") {
			return "", errors.New("protected path")
		}
	}
	return name, nil
}

func (w *Workspace) git(args ...string) ([]byte, error) {
	args = append([]string{"-c", "core.hooksPath=/dev/null", "-c", "core.pager=cat", "-c", "core.fsmonitor=false"}, args...)
	ctx, cancel := context.WithTimeout(context.Background(), 10*time.Second)
	defer cancel()
	cmd := exec.CommandContext(ctx, "git", args...)
	cmd.Dir = w.root
	cmd.Env = []string{"PATH=" + os.Getenv("PATH"), "HOME=/nonexistent", "GIT_CONFIG_NOSYSTEM=1", "GIT_CONFIG_GLOBAL=/dev/null", "GIT_OPTIONAL_LOCKS=0", "GIT_PAGER=cat"}
	var out bytes.Buffer
	cmd.Stdout = &limitedWriter{w: &out, remaining: MaxOutput + 1}
	cmd.Stderr = io.Discard
	err := cmd.Run()
	if out.Len() > MaxOutput {
		return nil, errors.New("git output exceeds limit")
	}
	return out.Bytes(), err
}

type limitedWriter struct {
	w         io.Writer
	remaining int
}

func (l *limitedWriter) Write(p []byte) (int, error) {
	n := len(p)
	if len(p) > l.remaining {
		p = p[:l.remaining]
	}
	if len(p) > 0 {
		if _, err := l.w.Write(p); err != nil {
			return 0, err
		}
		l.remaining -= len(p)
	}
	return n, nil
}

func (w *Workspace) Validate(name string) (string, error) {
	name, err := Clean(name)
	if err != nil {
		return "", err
	}
	_, err = w.git("check-ignore", "--no-index", "--quiet", "--", name)
	if err == nil {
		return "", errors.New("ignored path")
	}
	var exit *exec.ExitError
	if !errors.As(err, &exit) || exit.ExitCode() != 1 {
		return "", errors.New("could not check ignore policy")
	}
	return name, nil
}

func (w *Workspace) open(name string, flags int) (*os.File, error) {
	fd, err := unix.Openat2(int(w.dir.Fd()), name, &unix.OpenHow{
		Flags:   uint64(flags | unix.O_CLOEXEC | unix.O_NONBLOCK),
		Resolve: unix.RESOLVE_BENEATH | unix.RESOLVE_NO_SYMLINKS | unix.RESOLVE_NO_MAGICLINKS | unix.RESOLVE_NO_XDEV,
	})
	if err != nil {
		return nil, err
	}
	return os.NewFile(uintptr(fd), name), nil
}

func (w *Workspace) OpenDirectory(name string) (*os.File, error) {
	name, err := w.Validate(name)
	if err != nil {
		return nil, err
	}
	return w.open(name, unix.O_RDONLY|unix.O_DIRECTORY)
}

func SafeText(data []byte) bool {
	return utf8.Valid(data) && safeCharacters(string(data), true) && !secret.Match(data)
}

func safeCharacters(s string, whitespace bool) bool {
	for _, r := range s {
		if unicode.Is(unicode.Cf, r) || (unicode.IsControl(r) && !(whitespace && (r == '\n' || r == '\r' || r == '\t'))) {
			return false
		}
	}
	return true
}

func (w *Workspace) Read(name string) ([]byte, error) {
	name, err := w.Validate(name)
	if err != nil {
		return nil, err
	}
	f, err := w.open(name, unix.O_RDONLY)
	if err != nil {
		return nil, fmt.Errorf("cannot open file: %w", err)
	}
	defer f.Close()
	info, err := f.Stat()
	if err != nil || !info.Mode().IsRegular() {
		return nil, errors.New("not a regular file")
	}
	var st unix.Stat_t
	if err := unix.Fstat(int(f.Fd()), &st); err != nil || st.Nlink != 1 {
		return nil, errors.New("cannot read hard-linked file")
	}
	data, err := io.ReadAll(io.LimitReader(f, MaxFile+1))
	if err != nil {
		return nil, err
	}
	if len(data) > MaxFile {
		return nil, errors.New("file exceeds size limit")
	}
	if !SafeText(data) {
		return nil, errors.New("file contains binary or potentially sensitive content")
	}
	return data, nil
}

func (w *Workspace) Files() ([]string, error) {
	out, err := w.git("ls-files", "-z", "--cached", "--others", "--exclude-standard")
	if err != nil {
		return nil, errors.New("cannot list repository files")
	}
	var result []string
	seen := map[string]bool{}
	for _, name := range strings.Split(string(out), "\x00") {
		if name == "" || seen[name] {
			continue
		}
		seen[name] = true
		if _, err := w.Read(name); err == nil {
			result = append(result, name)
		}
	}
	return result, nil
}

func (w *Workspace) Status() (string, error) {
	dirty, err := w.Dirty()
	if err != nil {
		return "", err
	}
	var lines []string
	omitted := false
	for name, status := range dirty {
		if _, err := w.Read(name); err == nil {
			lines = append(lines, status+" "+name)
		} else {
			omitted = true
		}
	}
	if omitted {
		lines = append(lines, "[protected, deleted, or unreadable entries omitted]")
	}
	return strings.Join(lines, "\n"), nil
}

func (w *Workspace) Dirty() (map[string]string, error) {
	out, err := w.git("status", "--porcelain=v1", "--untracked-files=all", "-z", "--no-renames")
	if err != nil {
		return nil, errors.New("cannot inspect git status")
	}
	dirty := map[string]string{}
	for _, entry := range strings.Split(string(out), "\x00") {
		if len(entry) < 4 {
			continue
		}
		dirty[entry[3:]] = entry[:2]
	}
	return dirty, nil
}

func (w *Workspace) Diff(name string) (string, error) {
	name, err := w.Validate(name)
	if err != nil {
		return "", err
	}
	if _, err := w.Read(name); err != nil {
		return "", err
	}
	var combined []byte
	for _, args := range [][]string{
		{"diff", "--no-ext-diff", "--no-textconv", "--", name},
		{"diff", "--cached", "--no-ext-diff", "--no-textconv", "--", name},
	} {
		out, err := w.git(args...)
		if err != nil {
			return "", errors.New("cannot inspect diff")
		}
		combined = append(combined, out...)
	}
	if len(combined) > MaxOutput || !SafeText(combined) {
		return "", errors.New("diff exceeds limit or contains potentially sensitive content")
	}
	return string(combined), nil
}
