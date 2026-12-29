// Package config reads the service settings from the environment.
package config

import (
	"fmt"
	"os"
)

type Config struct {
	InternalSecret string
	GitHubToken    string
	Model          string
	HotelAPIURL    string
}

// Load returns an error naming the first missing variable.
func Load() (Config, error) {
	var cfg Config
	for _, v := range []struct {
		name string
		dst  *string
	}{
		{"ASSISTANT_INTERNAL_SECRET", &cfg.InternalSecret},
		{"COPILOT_GITHUB_TOKEN", &cfg.GitHubToken},
		{"ASSISTANT_MODEL", &cfg.Model},
		{"HOTEL_API_URL", &cfg.HotelAPIURL},
	} {
		if *v.dst = os.Getenv(v.name); *v.dst == "" {
			return Config{}, fmt.Errorf("%s is required", v.name)
		}
	}
	return cfg, nil
}
