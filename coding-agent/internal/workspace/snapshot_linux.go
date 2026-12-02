//go:build linux

package workspace

import (
	"context"
	"errors"
	"fmt"
	"io"
	"io/fs"
	"os"
	"path"
	"path/filepath"
	"strings"

	"golang.org/x/sys/unix"
)

const snapshotFileLimit = 128 << 20
const snapshotTotalLimit = 2 << 30
const snapshotCountLimit = 100000

type contextReader struct {
	ctx    context.Context
	reader io.Reader
}

func (r *contextReader) Read(p []byte) (int, error) {
	if err := r.ctx.Err(); err != nil {
		return 0, err
	}
	return r.reader.Read(p)
}

// Snapshot copies project inputs without exposing their contents to the model.
// The caller owns the private, empty destination and its cleanup.
func (w *Workspace) Snapshot(ctx context.Context, destination string, frontend bool) error {
	args := []string{"ls-files", "-z", "--cached", "--others", "--exclude-standard", "--", "backend"}
	if frontend {
		args = append(args, "frontend/package.json", "frontend/package-lock.json", "frontend/lib/openapi.d.ts", "openapi.json")
	}
	list, err := w.git(args...)
	if err != nil {
		return errors.New("cannot enumerate scratch inputs")
	}
	count, total := 0, int64(0)
	copyFile := func(name string) error {
		if err := ctx.Err(); err != nil {
			return err
		}
		f, err := w.open(name, unix.O_RDONLY)
		if err != nil {
			return fmt.Errorf("cannot open scratch input %s: %w", name, err)
		}
		defer f.Close()
		info, err := f.Stat()
		var st unix.Stat_t
		if err != nil || !info.Mode().IsRegular() || unix.Fstat(int(f.Fd()), &st) != nil || st.Nlink != 1 {
			return fmt.Errorf("scratch input %s is not a single-link regular file", name)
		}
		count++
		total += info.Size()
		if count > snapshotCountLimit || info.Size() > snapshotFileLimit || total > snapshotTotalLimit {
			return errors.New("scratch input limit exceeded")
		}
		target := filepath.Join(destination, filepath.FromSlash(name))
		if err := os.MkdirAll(filepath.Dir(target), 0700); err != nil {
			return err
		}
		out, err := os.OpenFile(target, os.O_WRONLY|os.O_CREATE|os.O_EXCL, info.Mode().Perm()&0755|0600)
		if err != nil {
			return err
		}
		n, copyErr := io.Copy(out, &contextReader{ctx: ctx, reader: io.LimitReader(f, snapshotFileLimit+1)})
		closeErr := out.Close()
		if copyErr != nil {
			return fmt.Errorf("scratch copy of %s failed: %w", name, copyErr)
		}
		if closeErr != nil {
			return fmt.Errorf("scratch copy of %s could not be closed: %w", name, closeErr)
		}
		if n != info.Size() {
			return fmt.Errorf("scratch input %s changed during copying", name)
		}
		return nil
	}
	seen := map[string]bool{}
	for _, name := range strings.Split(string(list), "\x00") {
		if name == "" || seen[name] {
			continue
		}
		seen[name] = true
		if _, err := Clean(name); err != nil {
			if name == "backend/.env" || name == "backend/.env.example" {
				continue
			}
			return errors.New("scratch source contains a protected path")
		}
		// This ignored local PHPStan configuration is not used by either workflow.
		if name == "backend/phpstan.neon" {
			continue
		}
		if _, err := w.Validate(name); err != nil {
			return fmt.Errorf("scratch source %s is unavailable: %w", name, err)
		}
		if err := copyFile(name); err != nil {
			if errors.Is(err, os.ErrNotExist) {
				continue
			}
			return err
		}
	}
	deps := []string{"backend/vendor"}
	if frontend {
		deps = append(deps, "frontend/node_modules")
	}
	for _, root := range deps {
		f, err := w.open(root, unix.O_RDONLY|unix.O_DIRECTORY)
		if err != nil {
			return fmt.Errorf("required installed dependencies %s unavailable: %w", root, err)
		}
		f.Close()
		err = filepath.WalkDir(filepath.Join(w.root, root), func(full string, entry fs.DirEntry, walkErr error) error {
			if err := ctx.Err(); err != nil {
				return err
			}
			if walkErr != nil {
				return walkErr
			}
			rel, err := filepath.Rel(w.root, full)
			if err != nil {
				return err
			}
			name := filepath.ToSlash(rel)
			if name == root {
				return nil
			}

			if !safeCharacters(name, false) || strings.ContainsAny(name, "\\\x00") {
				return errors.New("unsafe dependency path")
			}
			// Never copy environment files, credentials, or key material.
			base := strings.ToLower(entry.Name())
			if base == ".env" || strings.HasPrefix(base, ".env.") || base == ".envrc" || base == ".npmrc" || base == ".netrc" || base == "auth.json" || strings.HasSuffix(base, ".pem") || strings.HasSuffix(base, ".key") || strings.HasSuffix(base, ".p12") || strings.HasSuffix(base, ".pfx") {
				if name == "backend/vendor/fidry/cpu-core-counter/.envrc" {
					return nil
				}
				return errors.New("protected dependency path prevents scratch copying")
			}

			if entry.IsDir() {
				f, err := w.open(name, unix.O_RDONLY|unix.O_DIRECTORY)
				if err != nil {
					return err
				}
				f.Close()
				return os.MkdirAll(filepath.Join(destination, filepath.FromSlash(name)), 0700)
			}
			if entry.Type()&os.ModeSymlink != 0 {
				parent, err := w.open(path.Dir(name), unix.O_RDONLY|unix.O_DIRECTORY)
				if err != nil {
					return err
				}
				defer parent.Close()
				buf := make([]byte, 4096)
				n, err := unix.Readlinkat(int(parent.Fd()), path.Base(name), buf)
				if err != nil || n == len(buf) {
					return fmt.Errorf("cannot read dependency link %s", name)
				}
				target := string(buf[:n])
				resolved := path.Clean(path.Join(path.Dir(name), target))
				if path.IsAbs(target) || (resolved != root && !strings.HasPrefix(resolved, root+"/")) {
					return fmt.Errorf("unsafe dependency link %s", name)
				}
				count++
				if count > snapshotCountLimit {
					return errors.New("scratch input limit exceeded")
				}
				return os.Symlink(target, filepath.Join(destination, filepath.FromSlash(name)))
			}
			return copyFile(name)
		})
		if err != nil {
			return fmt.Errorf("copy %s: %w", root, err)
		}
	}
	return nil
}
