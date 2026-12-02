//go:build linux

package agent

import (
	"bufio"
	"bytes"
	"context"
	"errors"
	"fmt"
	"os"
	"os/exec"
	"path/filepath"
	"runtime"
	"strings"
	"testing"

	"github.com/irenakrakavetskaya/hotel-reservation/coding-agent/internal/workspace"
	copilot "github.com/microsoft/copilot-sdk/go/v2"
)

func TestIsolatedOperationsRequireApproval(t *testing.T) {
	h, _, _ := newHost(t, "n\n")
	if _, err := h.check(checkArg{Name: "backend-tests"}, copilot.ToolInvocation{}); err == nil {
		t.Fatal("backend setup ran without approval")
	}
	if _, err := h.generateAPI(emptyArg{}, copilot.ToolInvocation{}); err == nil {
		t.Fatal("generation ran without both paths in scope")
	}
	h.Allowed["openapi.json"] = true
	h.Allowed["frontend/lib/openapi.d.ts"] = true
	h.Console.In = bufio.NewReader(strings.NewReader("n\n"))
	if _, err := h.generateAPI(emptyArg{}, copilot.ToolInvocation{}); err == nil {
		t.Fatal("generation ran without approval")
	}
	for _, answers := range []string{"y\nn\n", "y\ny\nn\n"} {
		h.Console.In = bufio.NewReader(strings.NewReader(answers))
		if _, err := h.check(checkArg{Name: "backend-tests"}, copilot.ToolInvocation{}); err == nil {
			t.Fatal("backend tests ran without all separate approvals")
		}
	}
}

func TestGeneratedFileRejectsSymlink(t *testing.T) {
	dir := t.TempDir()
	if err := os.Mkdir(filepath.Join(dir, "project"), 0700); err != nil {
		t.Fatal(err)
	}
	if err := os.Symlink("/etc/passwd", filepath.Join(dir, "project", "openapi.json")); err != nil {
		t.Fatal(err)
	}
	if _, err := generatedFile(dir, "openapi.json"); err == nil {
		t.Fatal("generated symlink was followed")
	}
}

func TestScratchCleansUpOnlyOwnedResourcesOnFailure(t *testing.T) {
	bin := t.TempDir()
	log := filepath.Join(bin, "removed")
	script := fmt.Sprintf("#!/bin/sh\nif [ \"$2\" = inspect ]; then echo \"$FAKE_LABEL\"; else echo \"$3\" >> %q; fi\n", log)
	// The Docker wrapper intentionally drops inherited environment variables.
	script = strings.ReplaceAll(script, "$FAKE_LABEL", "owned")
	if err := os.WriteFile(filepath.Join(bin, "docker"), []byte(script), 0700); err != nil {
		t.Fatal(err)
	}
	t.Setenv("PATH", bin)
	err := scratch(func(_ string, d *isolatedDocker) error {
		d.token = "owned"
		d.resources = append(d.resources, dockerResource{"network", "own-network"})
		return errors.New("workflow failed")
	})
	if err == nil || !strings.Contains(err.Error(), "workflow failed") {
		t.Fatalf("workflow failure was lost: %v", err)
	}
	if data, err := os.ReadFile(log); err != nil || strings.TrimSpace(string(data)) != "own-network" {
		t.Fatalf("owned network was not cleaned up: %q, %v", data, err)
	}
	err = scratch(func(_ string, d *isolatedDocker) error {
		d.token = "different"
		d.resources = append(d.resources, dockerResource{"network", "other-network"})
		return nil
	})
	if err == nil || !strings.Contains(err.Error(), "refusing to remove unowned") {
		t.Fatalf("unowned resource was not rejected: %v", err)
	}
	if data, err := os.ReadFile(log); err != nil || strings.TrimSpace(string(data)) != "own-network" {
		t.Fatalf("unexpected resource removed: %q, %v", data, err)
	}
}

func TestGeneratedOutputShape(t *testing.T) {
	outputs := map[string][]byte{
		"openapi.json":              []byte(`{"openapi":"3.0.0","paths":{"/v1/hotels":{}}}`),
		"frontend/lib/openapi.d.ts": []byte("export interface paths {\n}\nexport interface components {\n}"),
	}
	if err := validateGenerated(outputs); err != nil {
		t.Fatal(err)
	}
	outputs["openapi.json"] = []byte(`{"openapi":"3.0.0","paths":[]}`)
	if err := validateGenerated(outputs); err == nil {
		t.Fatal("invalid OpenAPI accepted")
	}
	outputs["openapi.json"] = []byte(`{"openapi":"3.0.0","paths":{"/v1/hotels":{}}}`)
	outputs["frontend/lib/openapi.d.ts"] = []byte("not declarations")
	if err := validateGenerated(outputs); err == nil {
		t.Fatal("invalid declarations accepted")
	}
}

func TestGeneratedChangesRequireIndividualApproval(t *testing.T) {
	root := t.TempDir()
	for _, args := range [][]string{{"init", "-q"}, {"config", "user.email", "test@example.invalid"}, {"config", "user.name", "Test"}} {
		cmd := exec.Command("git", args...)
		cmd.Dir = root
		if err := cmd.Run(); err != nil {
			t.Fatal(err)
		}
	}
	if err := os.MkdirAll(filepath.Join(root, "frontend/lib"), 0700); err != nil {
		t.Fatal(err)
	}
	paths := []string{"openapi.json", "frontend/lib/openapi.d.ts"}
	for _, name := range paths {
		if err := os.WriteFile(filepath.Join(root, name), []byte("before"), 0600); err != nil {
			t.Fatal(err)
		}
	}
	for _, args := range [][]string{{"add", "."}, {"-c", "core.hooksPath=/dev/null", "commit", "-qm", "fixture"}} {
		cmd := exec.Command("git", args...)
		cmd.Dir = root
		if err := cmd.Run(); err != nil {
			t.Fatal(err)
		}
	}
	w, err := workspace.Open(root)
	if err != nil {
		t.Fatal(err)
	}
	defer w.Close()
	var preview bytes.Buffer
	h := &Host{Workspace: w, Console: &Console{In: bufio.NewReader(strings.NewReader("y\nn\n")), Out: &preview}}
	if err := h.SetScope(map[string]bool{paths[0]: true, paths[1]: true}); err != nil {
		t.Fatal(err)
	}
	_, err = h.applyGenerated(paths, map[string][]byte{paths[0]: []byte("first"), paths[1]: []byte("second")}, copilot.ToolInvocation{})
	if err == nil || !strings.Contains(err.Error(), "user rejected change") {
		t.Fatalf("expected second rejection, got %v", err)
	}
	for i, expected := range []string{"first", "before"} {
		content, err := os.ReadFile(filepath.Join(root, paths[i]))
		if err != nil || string(content) != expected {
			t.Fatalf("%s: %q, %v", paths[i], content, err)
		}
	}
	if !strings.Contains(preview.String(), `+"first"`) || !strings.Contains(preview.String(), `+"second"`) {
		t.Fatal("both changes were not displayed")
	}
}

// This opt-in integration test uses disposable resources and never approves a
// generated change to the real working tree.
func TestIsolatedWorkflows(t *testing.T) {
	if os.Getenv("CODING_AGENT_ISOLATED_TEST") != "1" {
		t.Skip("set CODING_AGENT_ISOLATED_TEST=1 to run disposable Docker workflows")
	}
	_, current, _, _ := runtime.Caller(0)
	root := filepath.Clean(filepath.Join(filepath.Dir(current), "../../.."))
	w, err := workspace.Open(root)
	if err != nil {
		t.Fatal(err)
	}
	defer w.Close()
	dirty, err := w.Dirty()
	if err != nil {
		t.Fatal(err)
	}
	var output bytes.Buffer
	h := &Host{Workspace: w, InitialDirty: dirty, Console: &Console{In: bufio.NewReader(strings.NewReader("y\ny\ny\n")), Out: &output}}
	if err := h.SetScope(map[string]bool{"openapi.json": true, "frontend/lib/openapi.d.ts": true}); err != nil {
		t.Fatal(err)
	}
	t.Run("backend", func(t *testing.T) {
		result, err := h.check(checkArg{Name: "backend-tests"}, copilot.ToolInvocation{TraceContext: context.Background()})
		if err != nil {
			t.Fatal(err)
		}
		t.Log(result)
	})
	t.Run("generation", func(t *testing.T) {
		h.Console.In = bufio.NewReader(strings.NewReader("y\nn\n"))
		result, err := h.generateAPI(emptyArg{}, copilot.ToolInvocation{TraceContext: context.Background()})
		if err != nil && !strings.Contains(err.Error(), "user rejected change") {
			t.Fatal(err)
		}
		if len(h.ChangedPaths) != 0 {
			t.Fatal("integration test unexpectedly changed the working tree")
		}
		t.Log(result)
	})
}
