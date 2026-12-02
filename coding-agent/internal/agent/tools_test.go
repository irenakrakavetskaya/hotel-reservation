//go:build linux

package agent

import (
	"bufio"
	"bytes"
	"context"
	"io"
	"os"
	"os/exec"
	"path/filepath"
	"strings"
	"testing"

	"github.com/irenakrakavetskaya/hotel-reservation/coding-agent/internal/workspace"
	copilot "github.com/microsoft/copilot-sdk/go/v2"
)

func newHost(t *testing.T, answer string) (*Host, string, *bytes.Buffer) {
	t.Helper()
	dir := t.TempDir()
	if out, err := exec.Command("git", "init", "-q", dir).CombinedOutput(); err != nil {
		t.Fatalf("git init: %v: %s", err, out)
	}
	w, err := workspace.Open(dir)
	if err != nil {
		t.Fatal(err)
	}
	t.Cleanup(func() { _ = w.Close() })
	var output bytes.Buffer
	h := &Host{Workspace: w, Console: &Console{In: bufio.NewReader(strings.NewReader(answer)), Out: &output}}
	if err := h.SetScope(map[string]bool{"new.txt": true}); err != nil {
		t.Fatal(err)
	}
	return h, dir, &output
}

func TestEditRequiresApprovalAndScope(t *testing.T) {
	h, dir, output := newHost(t, "n\n")
	if _, err := h.edit(editArg{Path: "other.txt", Content: "new"}, copilot.ToolInvocation{}); err == nil {
		t.Fatal("out-of-scope edit allowed")
	}
	if _, err := h.edit(editArg{Path: "new.txt", Content: "new"}, copilot.ToolInvocation{}); err == nil {
		t.Fatal("rejected edit allowed")
	}
	if _, err := os.Stat(filepath.Join(dir, "new.txt")); !os.IsNotExist(err) {
		t.Fatalf("file exists after rejection: %v", err)
	}
	if !strings.Contains(output.String(), `+"new"`) {
		t.Fatal("replacement was not presented before approval")
	}
	h.Console.In = bufio.NewReader(strings.NewReader("y\n"))
	if _, err := h.edit(editArg{Path: "new.txt", Content: "new"}, copilot.ToolInvocation{}); err != nil {
		t.Fatal(err)
	}
	if data, err := os.ReadFile(filepath.Join(dir, "new.txt")); err != nil || string(data) != "new" {
		t.Fatalf("approved edit: %q, %v", data, err)
	}
}

func TestEditPreservesExternalWork(t *testing.T) {
	h, dir, _ := newHost(t, "y\n")
	if err := os.WriteFile(filepath.Join(dir, "new.txt"), []byte("external"), 0600); err != nil {
		t.Fatal(err)
	}
	if _, err := h.edit(editArg{Path: "new.txt", Content: "replacement"}, copilot.ToolInvocation{}); err == nil {
		t.Fatal("external untracked work was overwritten")
	}
}

func TestReadOnlyToolsAndChecks(t *testing.T) {
	h, _, _ := newHost(t, "n\n")
	for _, tool := range h.Tools(false) {
		if tool.Name == "propose_edit" || tool.Name == "run_check" || tool.Name == "generate_api" {
			t.Fatalf("read-only tools expose %s", tool.Name)
		}
	}
	if _, err := h.check(checkArg{Name: "backend-tests"}, copilot.ToolInvocation{}); err == nil {
		t.Fatal("unverified database test was allowed")
	}
	if _, err := h.check(checkArg{Name: "frontend-tests"}, copilot.ToolInvocation{}); err == nil {
		t.Fatal("rejected check was allowed")
	}
}

type onRead struct {
	action func()
	done   bool
}

func (r *onRead) Read(p []byte) (int, error) {
	if r.done {
		return 0, io.EOF
	}
	r.done = true
	r.action()
	return copy(p, "y\n"), nil
}

func TestEditRejectsChangeDuringApproval(t *testing.T) {
	h, dir, _ := newHost(t, "")
	target := filepath.Join(dir, "new.txt")
	h.Console.In = bufio.NewReader(&onRead{action: func() {
		if err := os.WriteFile(target, []byte("other work"), 0600); err != nil {
			t.Fatal(err)
		}
	}})
	if _, err := h.edit(editArg{Path: "new.txt", Content: "agent"}, copilot.ToolInvocation{}); err == nil {
		t.Fatal("stale approved edit was applied")
	}
	if data, err := os.ReadFile(target); err != nil || string(data) != "other work" {
		t.Fatalf("external work changed: %q, %v", data, err)
	}
}

func TestCancelledApprovalCannotWrite(t *testing.T) {
	h, dir, _ := newHost(t, "y\n")
	ctx, cancel := context.WithCancel(context.Background())
	cancel()
	if _, err := h.edit(editArg{Path: "new.txt", Content: "agent"}, copilot.ToolInvocation{TraceContext: ctx}); err == nil {
		t.Fatal("cancelled edit succeeded")
	}
	if _, err := os.Stat(filepath.Join(dir, "new.txt")); !os.IsNotExist(err) {
		t.Fatalf("file exists after cancellation: %v", err)
	}
}

func TestApprovedCheckUsesRootedDirectory(t *testing.T) {
	h, dir, _ := newHost(t, "y\n")
	if err := os.Mkdir(filepath.Join(dir, "frontend"), 0700); err != nil {
		t.Fatal(err)
	}
	bin := t.TempDir()
	script := "#!/bin/sh\npwd\n"
	if err := os.WriteFile(filepath.Join(bin, "npm"), []byte(script), 0700); err != nil {
		t.Fatal(err)
	}
	t.Setenv("PATH", bin+string(os.PathListSeparator)+os.Getenv("PATH"))
	result, err := h.check(checkArg{Name: "frontend-tests"}, copilot.ToolInvocation{})
	if err != nil {
		t.Fatal(err)
	}
	if !strings.Contains(result.(string), filepath.Join(dir, "frontend")) {
		t.Fatalf("check ran in unexpected directory: %v", result)
	}
}

func TestCheckRejectsSymlinkDirectory(t *testing.T) {
	h, dir, _ := newHost(t, "y\n")
	if err := os.Symlink(t.TempDir(), filepath.Join(dir, "frontend")); err != nil {
		t.Fatal(err)
	}
	if _, err := h.check(checkArg{Name: "frontend-tests"}, copilot.ToolInvocation{}); err == nil {
		t.Fatal("check followed a symlink outside the workspace")
	}
}
