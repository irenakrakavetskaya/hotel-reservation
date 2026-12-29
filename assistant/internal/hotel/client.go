// Package hotel reads hotel data and exposes it to the model as tools.
package hotel

import (
	"context"
	"encoding/json"
	"fmt"
	"net/http"
	"time"
)

// Client reads the public Symfony endpoints.
type Client struct {
	base string
	http *http.Client
}

func NewClient(base string) *Client {
	return &Client{base: base, http: &http.Client{Timeout: 5 * time.Second}}
}

func (a *Client) get(ctx context.Context, path string, out any) error {
	req, err := http.NewRequestWithContext(ctx, http.MethodGet, a.base+path, nil)
	if err != nil {
		return err
	}
	req.Header.Set("Accept", "application/json")
	res, err := a.http.Do(req)
	if err != nil {
		return err
	}
	defer res.Body.Close()
	if res.StatusCode != http.StatusOK {
		return fmt.Errorf("hotel API returned status %d", res.StatusCode)
	}
	return json.NewDecoder(res.Body).Decode(out)
}

// Only the fields listed here ever reach the model.
type hotel struct {
	ID         int    `json:"id"`
	Name       string `json:"name"`
	City       string `json:"city"`
	Country    string `json:"country"`
	StarRating int    `json:"starRating"`
}

type roomType struct {
	ID           int      `json:"id"`
	Name         string   `json:"name"`
	MaxOccupancy int      `json:"maxOccupancy"`
	Amenities    []string `json:"amenities"`
}
