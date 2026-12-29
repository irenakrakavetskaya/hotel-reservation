// Command assistant answers hotel questions through the GitHub Copilot SDK.
package main

import (
	"context"
	"errors"
	"log"
	"net/http"
	"os"
	"os/signal"
	"syscall"
	"time"

	copilot "github.com/microsoft/copilot-sdk/go/v2"

	"github.com/irenakrakavetskaya/hotel-assistant/internal/agent"
	"github.com/irenakrakavetskaya/hotel-assistant/internal/config"
	"github.com/irenakrakavetskaya/hotel-assistant/internal/hotel"
	"github.com/irenakrakavetskaya/hotel-assistant/internal/httpapi"
)

func main() {
	ctx, stop := signal.NotifyContext(context.Background(), os.Interrupt, syscall.SIGTERM)
	defer stop()

	cfg, err := config.Load()
	if err != nil {
		log.Fatal(err)
	}
	client := copilot.NewClient(&copilot.ClientOptions{
		Mode:    copilot.ModeEmpty, // no shell, file or web tools
		GitHub:  copilot.ClientGitHubOptions{Token: cfg.GitHubToken},
		Runtime: copilot.SpawnedStdioConnection{BaseDirectory: "/tmp/copilot"},
	})
	if err := client.Start(ctx); err != nil {
		log.Fatalf("start Copilot: %v", err)
	}
	defer func() { _ = client.Stop() }()

	tools := hotel.Tools(hotel.NewClient(cfg.HotelAPIURL))
	assistant := agent.New(client, cfg.Model, tools)
	server := &http.Server{
		Addr:              ":3001",
		Handler:           httpapi.NewHandler(cfg.InternalSecret, assistant.Reply),
		ReadHeaderTimeout: 5 * time.Second,
		ReadTimeout:       10 * time.Second,
		WriteTimeout:      agent.ReplyTimeout + 10*time.Second,
	}
	go func() {
		<-ctx.Done()
		shutdown, done := context.WithTimeout(context.Background(), 10*time.Second)
		defer done()
		_ = server.Shutdown(shutdown)
	}()
	if err := server.ListenAndServe(); !errors.Is(err, http.ErrServerClosed) {
		log.Printf("serve: %v", err)
	}
}
