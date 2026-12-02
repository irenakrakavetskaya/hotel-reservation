//go:build linux

package workspace

import (
	"os"
	"os/exec"
	"path/filepath"
	"strings"
	"testing"
)

func testWorkspace(t *testing.T) (*Workspace, string) {
	t.Helper()
	dir := t.TempDir()
	cmd := exec.Command("git", "init", "-q", dir)
	if out, err := cmd.CombinedOutput(); err != nil {
		t.Fatalf("git init: %v: %s", err, out)
	}
	w, err := Open(dir)
	if err != nil {
		t.Fatal(err)
	}
	t.Cleanup(func() { _ = w.Close() })
	return w, dir
}

func TestReadRejectsUnsafePaths(t *testing.T) {
	w, dir := testWorkspace(t)
	for name, content := range map[string]string{
		"safe.txt": "hello", ".env": "secret", ".gitignore": "ignored.txt\n",
		"ignored.txt": "ignored", "sensitive.txt": "-----BEGIN PRIVATE KEY-----",
		"large.txt": strings.Repeat("a", MaxFile+1),
	} {
		if err := os.WriteFile(filepath.Join(dir, name), []byte(content), 0600); err != nil {
			t.Fatal(err)
		}
	}
	if err := os.Symlink("safe.txt", filepath.Join(dir, "link.txt")); err != nil {
		t.Fatal(err)
	}
	if err := os.Link(filepath.Join(dir, "safe.txt"), filepath.Join(dir, "hardlink.txt")); err != nil {
		t.Fatal(err)
	}
	for _, name := range []string{"../outside", "/etc/passwd", ".env", ".git/config", "ignored.txt", "sensitive.txt", "large.txt", "link.txt", "hardlink.txt"} {
		if _, err := w.Read(name); err == nil {
			t.Errorf("Read(%q) unexpectedly succeeded", name)
		}

	}
	if err := os.Remove(filepath.Join(dir, "hardlink.txt")); err != nil {
		t.Fatal(err)
	}
	if data, err := w.Read("safe.txt"); err != nil || string(data) != "hello" {
		t.Fatalf("safe read: %q, %v", data, err)
	}
}

func TestUnsafeTerminalTextRejected(t *testing.T) {
	for _, s := range []string{"hello\x1b[2J", "safe\u202eevil", "github_pat_012345678901234567890123"} {
		if SafeText([]byte(s)) {
			t.Errorf("unsafe content accepted: %q", s)
		}
	}
}

func TestReplaceChecksBeforeAndPreventsSymlink(t *testing.T) {
	w, dir := testWorkspace(t)
	if err := os.WriteFile(filepath.Join(dir, "file.txt"), []byte("original"), 0600); err != nil {
		t.Fatal(err)
	}
	if err := w.Replace("file.txt", []byte("old"), []byte("new"), true, false); err == nil {
		t.Fatal("stale edit succeeded")
	}
	if err := w.Replace("file.txt", []byte("original"), []byte("new"), true, false); err != nil {
		t.Fatal(err)
	}
	if data, err := os.ReadFile(filepath.Join(dir, "file.txt")); err != nil || string(data) != "new" {
		t.Fatalf("unexpected content: %q, %v", data, err)
	}
	if err := os.Symlink("file.txt", filepath.Join(dir, "link.txt")); err != nil {
		t.Fatal(err)
	}
	if err := w.Replace("link.txt", nil, []byte("oops"), false, false); err == nil {
		t.Fatal("symlink edit succeeded")
	}
	if err := w.Replace("created.txt", nil, []byte("created"), false, false); err != nil {
		t.Fatal(err)
	}
	if err := w.Replace("created.txt", nil, []byte("overwrite"), false, false); err == nil {
		t.Fatal("existing file was overwritten by creation")
	}
}
