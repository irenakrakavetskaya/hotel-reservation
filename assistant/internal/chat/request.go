// Package chat holds the types shared by the HTTP layer and the agent.
package chat

import (
	"encoding/json"
	"fmt"
	"strings"
	"unicode/utf8"
)

// Request is one guest message with the earlier exchanges.
type Request struct {
	Message string      `json:"message"`
	History [][2]string `json:"history"`
}

func (r Request) Valid() bool {
	n := utf8.RuneCountInString(r.Message)
	return strings.TrimSpace(r.Message) != "" && n <= 1000 && len(r.History) <= 5
}

func (r Request) Prompt() string {
	if len(r.History) == 0 {
		return r.Message
	}
	history, _ := json.Marshal(r.History) // strings always marshal
	return fmt.Sprintf("Earlier turns: %s\n\nGuest: %s", history, r.Message)
}
