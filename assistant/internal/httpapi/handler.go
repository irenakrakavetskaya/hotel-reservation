// Package httpapi is the internal HTTP interface of the service.
package httpapi

import (
	"context"
	"crypto/subtle"
	"encoding/json"
	"log"
	"net/http"

	"github.com/irenakrakavetskaya/hotel-assistant/internal/chat"
)

// ReplyFunc produces the answer to a validated request.
type ReplyFunc func(context.Context, chat.Request) (string, error)

// NewHandler serves POST /chat for callers that know the shared secret.
func NewHandler(secret string, reply ReplyFunc) http.Handler {
	mux := http.NewServeMux()
	mux.HandleFunc("POST /chat", func(w http.ResponseWriter, r *http.Request) {
		if subtle.ConstantTimeCompare([]byte(r.Header.Get("X-Internal-Secret")), []byte(secret)) != 1 {
			w.WriteHeader(http.StatusUnauthorized)
			return
		}
		var req chat.Request
		if err := json.NewDecoder(http.MaxBytesReader(w, r.Body, 64<<10)).Decode(&req); err != nil || !req.Valid() {
			w.WriteHeader(http.StatusUnprocessableEntity)
			return
		}
		answer, err := reply(r.Context(), req)
		if err != nil {
			log.Printf("chat: %v", err)
			http.Error(w, "assistant unavailable", http.StatusServiceUnavailable)
			return
		}
		w.Header().Set("Content-Type", "application/json")
		_ = json.NewEncoder(w).Encode(map[string]string{"reply": answer})
	})
	return mux
}
