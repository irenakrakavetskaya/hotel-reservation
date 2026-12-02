//go:build linux

package main

import (
	"context"
	"os"
	"testing"
	"time"

	"github.com/irenakrakavetskaya/hotel-reservation/coding-agent/internal/agent"
	copilot "github.com/microsoft/copilot-sdk/go/v2"
)

func TestRuntimeToolSurface(t *testing.T) {
	if os.Getenv("CODING_AGENT_RUNTIME_TEST") != "1" {
		t.Skip("set CODING_AGENT_RUNTIME_TEST=1 with a bundled runtime")
	}
	t.Setenv("HOME", t.TempDir())
	for _, name := range []string{"COPILOT_GITHUB_TOKEN", "GH_TOKEN", "GITHUB_TOKEN", "COPILOT_API_TOKEN", "COPILOT_CLI_PATH"} {
		t.Setenv(name, "")
	}
	ctx, cancel := context.WithTimeout(context.Background(), time.Minute)
	defer cancel()
	client := copilot.NewClient(&copilot.ClientOptions{
		Mode:    copilot.ModeEmpty,
		Runtime: copilot.InProcessConnection{BaseDirectory: t.TempDir()},
		GitHub:  copilot.ClientGitHubOptions{UseLoggedInUser: copilot.Bool(false)},
	})
	if err := client.Start(ctx); err != nil {
		t.Fatal(err)
	}
	defer func() {
		if err := client.Stop(); err != nil {
			t.Error(err)
		}
	}()
	host := &agent.Host{}
	for _, write := range []bool{false, true} {
		tools := host.Tools(write)
		allowed := make([]string, 0, len(tools))
		for _, tool := range tools {
			allowed = append(allowed, "custom:"+tool.Name)
		}
		session, err := client.CreateSession(ctx, &copilot.CreateSessionOptions{
			Model:                 "auto",
			EnableConfigDiscovery: copilot.Bool(false),
			Tools:                 copilot.SessionToolOptions{Definitions: tools, AvailableTools: allowed},
			Agents:                copilot.SessionAgentOptions{IncludedBuiltinAgents: []string{}},
		})
		if err != nil {
			t.Fatal(err)
		}
		if err := verifyTools(ctx, session, tools); err != nil {
			_ = session.Disconnect()
			t.Fatal(err)
		}
		if err := session.Disconnect(); err != nil {
			t.Fatal(err)
		}
	}
}
