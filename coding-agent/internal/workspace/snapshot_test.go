//go:build linux

package workspace

import (
	"context"
	"os"
	"os/exec"
	"path/filepath"
	"strings"
	"testing"
)

func snapshotFixture(t *testing.T) (string, *Workspace) {
	t.Helper()
	root := t.TempDir()
	if err := exec.Command("git", "init", "-q", root).Run(); err != nil {
		t.Fatal(err)
	}
	for _, name := range []string{"backend/vendor/pkg", "frontend/node_modules/pkg", "frontend/lib"} {
		if err := os.MkdirAll(filepath.Join(root, name), 0700); err != nil {
			t.Fatal(err)
		}
	}
	for name, content := range map[string]string{
		".gitignore":                        "backend/vendor/\nfrontend/node_modules/\n",
		"backend/source.php":                strings.Repeat("x", MaxFile+1),
		"backend/.env":                      "private",
		"backend/vendor/pkg/main.php":       "dependency",
		"frontend/node_modules/pkg/main.js": "dependency",
		"frontend/package.json":             "{}",
		"frontend/lib/openapi.d.ts":         "export {}",
		"openapi.json":                      "{}",
	} {
		if err := os.WriteFile(filepath.Join(root, name), []byte(content), 0600); err != nil {
			t.Fatal(err)
		}
	}
	w, err := Open(root)
	if err != nil {
		t.Fatal(err)
	}
	t.Cleanup(func() { _ = w.Close() })
	return root, w
}

func TestSnapshotCopiesLargeInputsAndSafeLinksButNotEnvironment(t *testing.T) {
	root, w := snapshotFixture(t)
	if err := os.Symlink("main.js", filepath.Join(root, "frontend/node_modules/pkg/link")); err != nil {
		t.Fatal(err)
	}
	dest := t.TempDir()
	if err := w.Snapshot(context.Background(), dest, true); err != nil {
		t.Fatal(err)
	}
	data, err := os.ReadFile(filepath.Join(dest, "backend/source.php"))
	if err != nil || len(data) != MaxFile+1 {
		t.Fatalf("large source not copied: %d %v", len(data), err)
	}
	for _, name := range []string{"backend/.env"} {
		if _, err := os.Lstat(filepath.Join(dest, name)); !os.IsNotExist(err) {
			t.Fatalf("protected file copied: %s", name)
		}
	}
	if target, err := os.Readlink(filepath.Join(dest, "frontend/node_modules/pkg/link")); err != nil || target != "main.js" {
		t.Fatalf("safe link not preserved: %q %v", target, err)
	}
}

func TestSnapshotRejectsProtectedDependency(t *testing.T) {
	root, w := snapshotFixture(t)
	if err := os.WriteFile(filepath.Join(root, "backend/vendor/pkg/.env"), []byte("private"), 0600); err != nil {
		t.Fatal(err)
	}
	if err := w.Snapshot(context.Background(), t.TempDir(), false); err == nil {
		t.Fatal("protected dependency did not block copying")
	}
}

func TestSnapshotRejectsEscapingDependencyLink(t *testing.T) {
	root, w := snapshotFixture(t)
	if err := os.Symlink("/etc/passwd", filepath.Join(root, "backend/vendor/pkg/link")); err != nil {
		t.Fatal(err)
	}
	if err := w.Snapshot(context.Background(), t.TempDir(), false); err == nil {
		t.Fatal("escaping symlink was copied")
	}
}

func TestSnapshotHonorsCancellation(t *testing.T) {
	_, w := snapshotFixture(t)
	ctx, cancel := context.WithCancel(context.Background())
	cancel()
	if err := w.Snapshot(ctx, t.TempDir(), false); err == nil {
		t.Fatal("cancelled snapshot succeeded")
	}
}
