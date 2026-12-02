package agent

import (
	"bufio"
	"bytes"
	"context"
	"errors"
	"fmt"
	"io"
	"os"
	"os/exec"
	"strconv"
	"strings"
	"sync"
	"syscall"
	"time"

	"github.com/irenakrakavetskaya/hotel-reservation/coding-agent/internal/workspace"
	copilot "github.com/microsoft/copilot-sdk/go/v2"
)

type Console struct {
	In      *bufio.Reader
	Out     io.Writer
	Mu      sync.Mutex
	Context context.Context
	closed  bool
}

func (c *Console) Ask(message string) (string, error) {
	return c.ask(context.Background(), message)
}

func (c *Console) ask(ctx context.Context, message string) (string, error) {
	if c.closed {
		return "", errors.New("console is unavailable after cancellation")
	}
	if _, err := fmt.Fprint(c.Out, message); err != nil {
		return "", err
	}
	type response struct {
		text string
		err  error
	}
	result := make(chan response, 1)
	go func() {
		s, err := c.In.ReadString('\n')
		result <- response{s, err}
	}()
	base := c.Context
	if base == nil {
		base = context.Background()
	}
	select {
	case r := <-result:
		if r.err != nil {
			return "", r.err
		}
		return strings.TrimSpace(r.text), nil
	case <-ctx.Done():
		c.closed = true
		return "", ctx.Err()
	case <-base.Done():
		c.closed = true
		return "", base.Err()
	}
}

func (c *Console) Approve(message string) bool {
	return c.approve(context.Background(), message)
}

func (c *Console) approve(ctx context.Context, message string) bool {
	if ctx == nil {
		ctx = context.Background()
	}
	s, err := c.ask(ctx, message+" [y/N] ")
	return err == nil && (s == "y" || s == "Y")
}

type Host struct {
	Workspace    *workspace.Workspace
	Console      *Console
	Allowed      map[string]bool
	InitialDirty map[string]string
	Snapshots    map[string]Snapshot
	Approved     bool
	Changes      map[string][]byte
	ChangedPaths map[string]bool
	EditPreviews []string
	Checks       []string
}

type Snapshot struct {
	Exists  bool
	Content []byte
}

func (h *Host) SetScope(paths map[string]bool) error {
	dirty, err := h.Workspace.Dirty()
	if err != nil {
		return err
	}
	snapshots := make(map[string]Snapshot, len(paths))
	for name := range paths {
		if _, err := h.Workspace.Validate(name); err != nil {
			return err
		}
		if _, found := h.InitialDirty[name]; found {
			return fmt.Errorf("%s has pre-existing changes", name)
		}
		if _, found := dirty[name]; found {
			return fmt.Errorf("%s changed since the initial status", name)
		}
		content, err := h.Workspace.Read(name)
		if err != nil && !errors.Is(err, os.ErrNotExist) {
			return err
		}
		snapshots[name] = Snapshot{Exists: err == nil, Content: content}
	}
	h.Snapshots = snapshots
	h.Allowed = paths
	h.Approved = true
	return nil
}

type pathArg struct {
	Path string `json:"path" jsonschema:"Repository-relative path"`
}
type searchArg struct {
	Query string `json:"query" jsonschema:"Literal text to find"`
}
type editArg struct {
	Path    string `json:"path" jsonschema:"Approved repository-relative path"`
	Content string `json:"content" jsonschema:"Complete replacement text"`
	Delete  bool   `json:"delete" jsonschema:"Delete the existing file"`
}
type checkArg struct {
	Name string `json:"name" jsonschema:"Name of the approved fixed check"`
}
type emptyArg struct{}

func (h *Host) Tools(write bool) []copilot.Tool {
	tools := []copilot.Tool{
		copilot.DefineTool("list_files", "List readable repository files; protected and ignored files are omitted.", func(_ emptyArg, _ copilot.ToolInvocation) (any, error) {
			files, err := h.Workspace.Files()
			if err != nil {
				return nil, err
			}
			return struct {
				Files  []string `json:"files"`
				Notice string   `json:"notice"`
			}{files, "Protected, ignored, binary, and unreadable files are omitted."}, nil
		}),
		copilot.DefineTool("read_file", "Read a bounded, non-sensitive repository file.", func(p pathArg, _ copilot.ToolInvocation) (any, error) {
			b, err := h.Workspace.Read(p.Path)
			return string(b), err
		}),
		copilot.DefineTool("search_files", "Search readable files for literal text.", func(p searchArg, _ copilot.ToolInvocation) (any, error) {
			if p.Query == "" || len(p.Query) > 200 || strings.ContainsAny(p.Query, "\r\n") {
				return nil, errors.New("invalid search text")
			}
			names, err := h.Workspace.Files()
			if err != nil {
				return nil, err
			}
			var out []string
			size := 0
			for _, name := range names {
				b, err := h.Workspace.Read(name)
				if err != nil {
					continue
				}
				for n, line := range strings.Split(string(b), "\n") {
					if strings.Contains(line, p.Query) {
						item := fmt.Sprintf("%s:%d: %s", name, n+1, line)
						size += len(item)
						if size > workspace.MaxOutput {
							return append(out, "[results truncated]"), nil
						}
						out = append(out, item)
					}
				}
			}
			return out, nil
		}),
		copilot.DefineTool("git_status", "Show filtered Git status; protected entries are omitted.", func(_ emptyArg, _ copilot.ToolInvocation) (any, error) {
			return h.Workspace.Status()
		}),
		copilot.DefineTool("git_diff", "Show filtered staged and unstaged diff for one readable file.", func(p pathArg, _ copilot.ToolInvocation) (any, error) {
			return h.Workspace.Diff(p.Path)
		}),
	}
	if write {
		tools = append(tools,
			copilot.DefineTool("propose_edit", "Propose a complete replacement or deletion for an explicitly approved path. The user must approve the actual change.", h.edit),
			copilot.DefineTool("run_check", "Request one fixed project check, including isolated backend-tests; the user must approve its execution.", h.check),
			copilot.DefineTool("generate_api", "Generate OpenAPI and frontend types in an isolated scratch workspace; both output paths and each change require approval.", h.generateAPI),
		)
	}
	for i := range tools {
		tools[i].SkipPermission = true
	}
	return tools
}

func (h *Host) edit(p editArg, inv copilot.ToolInvocation) (any, error) {
	h.Console.Mu.Lock()
	defer h.Console.Mu.Unlock()
	return h.editLocked(p, inv)
}

func (h *Host) editLocked(p editArg, inv copilot.ToolInvocation) (any, error) {
	if !h.Approved || !h.Allowed[p.Path] {
		return nil, errors.New("path is outside the user-approved plan")
	}
	if _, dirty := h.InitialDirty[p.Path]; dirty {
		return nil, errors.New("file had pre-existing changes; refusing to overwrite")
	}
	dirty, err := h.Workspace.Dirty()
	if err != nil {
		return nil, err
	}
	previous, owned := h.Changes[p.Path]
	if _, changed := dirty[p.Path]; changed && !owned {
		return nil, errors.New("file changed outside this agent since the initial status")
	}
	if _, err := h.Workspace.Validate(p.Path); err != nil {
		return nil, err
	}
	before, err := h.Workspace.Read(p.Path)
	existed := err == nil
	if err != nil && !errors.Is(err, os.ErrNotExist) {
		return nil, err
	}
	snapshot, ok := h.Snapshots[p.Path]
	if !ok || snapshot.Exists != existed || !bytes.Equal(snapshot.Content, before) {
		return nil, errors.New("file changed since the plan was approved or the previous edit")
	}
	if owned && (!existed || !bytes.Equal(before, previous)) {
		return nil, errors.New("agent-modified file changed since the previous edit")
	}
	after := []byte(p.Content)
	if len(after) > workspace.MaxFile || (!p.Delete && !workspace.SafeText(after)) {
		return nil, errors.New("replacement is binary, sensitive, or too large")
	}
	if p.Delete && !existed {
		return nil, errors.New("cannot delete missing file")
	}
	var preview bytes.Buffer
	fmt.Fprintf(&preview, "\nProposed change: %s\n--- current\n", p.Path)
	for _, line := range strings.Split(string(before), "\n") {
		fmt.Fprintf(&preview, "-%s\n", strconv.Quote(line))
	}
	fmt.Fprintln(&preview, "+++ proposed")
	if !p.Delete {
		for _, line := range strings.Split(p.Content, "\n") {
			fmt.Fprintf(&preview, "+%s\n", strconv.Quote(line))
		}
	}
	if _, err := h.Console.Out.Write(preview.Bytes()); err != nil {
		return nil, fmt.Errorf("cannot display preview: %w", err)
	}
	if !h.Console.approve(inv.TraceContext, "Apply this exact change?") {
		return nil, errors.New("user rejected change")
	}
	if inv.TraceContext != nil && inv.TraceContext.Err() != nil {
		return nil, errors.New("tool request cancelled")
	}
	if err := h.Workspace.Replace(p.Path, before, after, existed, p.Delete); err != nil {
		return nil, err
	}
	if h.Changes == nil {
		h.Changes = make(map[string][]byte)
	}
	if h.ChangedPaths == nil {
		h.ChangedPaths = make(map[string]bool)
	}
	h.ChangedPaths[p.Path] = true
	h.EditPreviews = append(h.EditPreviews, preview.String())
	h.Snapshots[p.Path] = Snapshot{Exists: !p.Delete, Content: append([]byte(nil), after...)}
	if p.Delete {
		delete(h.Changes, p.Path)
	} else {
		h.Changes[p.Path] = append([]byte(nil), after...)
	}
	return "Applied approved change.", nil
}

type checkSpec struct {
	dir, command string
	args         []string
}

var checks = map[string]checkSpec{
	"backend-lint":       {"backend", "composer", []string{"lint"}},
	"backend-openapi":    {"backend", "composer", []string{"openapi:check"}},
	"frontend-lint":      {"frontend", "npm", []string{"run", "lint"}},
	"frontend-typecheck": {"frontend", "npm", []string{"run", "typecheck"}},
	"frontend-api":       {"frontend", "npm", []string{"run", "check:api"}},
	"frontend-tests":     {"frontend", "npm", []string{"test"}},
	"worker-tests":       {"report-worker", "go", []string{"test", "./..."}},
}

func (h *Host) check(p checkArg, inv copilot.ToolInvocation) (any, error) {
	h.Console.Mu.Lock()
	defer h.Console.Mu.Unlock()
	if !h.Approved {
		return nil, errors.New("plan not approved")
	}
	if p.Name == "backend-tests" {
		return h.backendTests(inv)
	}
	spec, ok := checks[p.Name]
	if !ok {
		return nil, errors.New("unknown check")
	}
	message := fmt.Sprintf("Run %s in %s? Project code may modify files or access services.", p.Name, spec.dir)
	if !h.Console.approve(inv.TraceContext, message) {
		return nil, errors.New("user rejected check")
	}
	ctx := inv.TraceContext
	if ctx == nil {
		ctx = context.Background()
	}
	ctx, cancel := context.WithTimeout(ctx, 5*time.Minute)
	defer cancel()
	dir, err := h.Workspace.OpenDirectory(spec.dir)
	if err != nil {
		return nil, fmt.Errorf("check working directory is unavailable: %w", err)
	}
	defer dir.Close()
	if spec.dir == "backend" {
		probe := exec.CommandContext(ctx, "php", "-r", "exit(PHP_VERSION_ID >= 80500 && PHP_VERSION_ID < 90000 ? 0 : 1);")
		probe.Env = []string{"PATH=" + os.Getenv("PATH")}
		if err := probe.Run(); err != nil {
			h.Checks = append(h.Checks, p.Name+": unavailable (PHP 8.5 required)")
			return nil, errors.New("backend checks require PHP 8.5 or later below 9")
		}
	}
	cmd := exec.CommandContext(ctx, spec.command, spec.args...)
	cmd.Dir = fmt.Sprintf("/proc/self/fd/%d", dir.Fd())
	cmd.Env = []string{"PATH=" + os.Getenv("PATH"), "HOME=" + os.Getenv("HOME"), "CI=1"}
	cmd.SysProcAttr = &syscall.SysProcAttr{Setpgid: true}
	cmd.Cancel = func() error {
		return syscall.Kill(-cmd.Process.Pid, syscall.SIGKILL)
	}
	cmd.WaitDelay = 5 * time.Second
	var output cappedBuffer
	cmd.Stdout = &output
	cmd.Stderr = &output
	err = cmd.Run()
	out := output.Bytes()
	if output.truncated || !workspace.SafeText(out) {
		out = []byte("[output omitted: too large or potentially sensitive]")
	}
	if err != nil {
		h.Checks = append(h.Checks, p.Name+": failed")
		return nil, fmt.Errorf("check failed: %v; output: %s", err, out)
	}
	h.Checks = append(h.Checks, p.Name+": passed")
	return fmt.Sprintf("Check passed. Output:\n%s", out), nil
}

type cappedBuffer struct {
	bytes.Buffer
	truncated bool
}

func (b *cappedBuffer) Write(p []byte) (int, error) {
	n := len(p)
	left := workspace.MaxOutput - b.Len()
	if len(p) > left {
		p = p[:left]
		b.truncated = true
	}
	_, err := b.Buffer.Write(p)
	return n, err
}
