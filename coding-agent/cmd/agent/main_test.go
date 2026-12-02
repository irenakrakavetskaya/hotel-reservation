//go:build linux

package main

import (
	"strings"
	"testing"

	"github.com/irenakrakavetskaya/hotel-reservation/coding-agent/internal/workspace"
)

func TestProjectInstructionsAccessible(t *testing.T) {
	w, err := workspace.Open("../../..")
	if err != nil {
		t.Fatal(err)
	}
	t.Cleanup(func() { _ = w.Close() })
	if _, err := w.Read("AGENTS.md"); err != nil {
		t.Fatalf("project guide: %v", err)
	}
	text, err := relevantInstructions(w, map[string]bool{
		"backend/src/Domain/Reservation/example.php": true,
		"frontend/example.ts":                        true,
		"report-worker/example.go":                   true,
	})
	if err != nil {
		t.Fatal(err)
	}
	for _, name := range []string{"backend-symfony.md", "frontend-nextjs.md", "report-worker-go.md", "reservation-domain/SKILL.md", "api-scaffold/SKILL.md", "git-and-ci.md"} {
		if !strings.Contains(text, name) {
			t.Errorf("missing applicable instruction %s", name)
		}
	}
}
