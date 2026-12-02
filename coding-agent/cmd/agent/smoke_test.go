//go:build linux

package main

import (
	"context"
	"os"
	"strings"
	"sync/atomic"
	"testing"
	"time"

	copilot "github.com/microsoft/copilot-sdk/go/v2"
)

func TestCopilotSmoke(t *testing.T) {
	if os.Getenv("CODING_AGENT_SMOKE") != "1" {
		t.Skip("set CODING_AGENT_SMOKE=1 to run an authenticated live SDK smoke test")
	}
	ctx, cancel := context.WithTimeout(context.Background(), 2*time.Minute)
	defer cancel()
	client := copilot.NewClient(&copilot.ClientOptions{Mode: copilot.ModeEmpty, Runtime: copilot.InProcessConnection{BaseDirectory: t.TempDir()}})
	if err := client.Start(ctx); err != nil {
		t.Fatal(err)
	}
	t.Cleanup(func() {
		if err := client.Stop(); err != nil {
			t.Error(err)
		}
	})
	var called atomic.Bool
	tool := copilot.DefineTool("sample", "Return a test value", func(_ struct{}, _ copilot.ToolInvocation) (string, error) {
		called.Store(true)
		return "sample-value", nil
	})
	tool.SkipPermission = true
	response, err := turn(ctx, client, "auto", []copilot.Tool{tool}, "Use only the supplied tool.", "Call the sample tool and return its value.")
	if err != nil {
		t.Fatal(err)
	}
	if !called.Load() || !strings.Contains(response, "sample-value") {
		t.Fatalf("unexpected tool invocation or response: %q", response)
	}
}
