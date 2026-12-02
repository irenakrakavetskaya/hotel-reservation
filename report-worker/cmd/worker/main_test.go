package main

import (
	"os"
	"testing"

	amqp "github.com/rabbitmq/amqp091-go"
)

func TestAMQPComponentsRoundTrip(t *testing.T) {
	unsetForTest(t, "AMQP_URL")
	t.Setenv("APP_AMQP_USER", "user@domain")
	t.Setenv("APP_AMQP_PASSWORD", "p%40:@/?# ö")
	t.Setenv("APP_AMQP_VHOST", "/")

	dsn, err := amqpConfig()
	if err != nil {
		t.Fatal(err)
	}
	uri, err := amqp.ParseURI(dsn)
	if err != nil {
		t.Fatal(err)
	}
	if uri.Username != "user@domain" || uri.Password != "p%40:@/?# ö" || uri.Vhost != "/" {
		t.Fatal("AMQP components did not round-trip")
	}
}

func TestAMQPInputs(t *testing.T) {
	for _, name := range []string{"APP_AMQP_USER", "APP_AMQP_PASSWORD", "APP_AMQP_VHOST", "AMQP_URL"} {
		unsetForTest(t, name)
	}
	t.Setenv("AMQP_URL", "amqp://example/")
	if dsn, err := amqpConfig(); err != nil || dsn != "amqp://example/" {
		t.Fatal("direct AMQP URL was not preserved")
	}
	t.Setenv("APP_AMQP_USER", "user")
	if _, err := amqpConfig(); err == nil {
		t.Fatal("expected ambiguous configuration to fail")
	}
	unsetForTest(t, "AMQP_URL")
	t.Setenv("APP_AMQP_PASSWORD", "")
	t.Setenv("APP_AMQP_VHOST", "/")
	if _, err := amqpConfig(); err == nil {
		t.Fatal("expected an empty password to fail")
	}
	t.Setenv("APP_AMQP_PASSWORD", string([]byte{0xff}))
	if _, err := amqpConfig(); err == nil {
		t.Fatal("expected invalid UTF-8 to fail")
	}
}

func unsetForTest(t *testing.T, name string) {
	t.Helper()
	value, present := os.LookupEnv(name)
	if err := os.Unsetenv(name); err != nil {
		t.Fatal(err)
	}
	t.Cleanup(func() {
		if present {
			_ = os.Setenv(name, value)
		} else {
			_ = os.Unsetenv(name)
		}
	})
}
