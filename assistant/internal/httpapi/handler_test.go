package httpapi

import (
	"context"
	"net/http"
	"net/http/httptest"
	"strings"
	"testing"

	"github.com/irenakrakavetskaya/hotel-assistant/internal/chat"
)

func TestHandler(t *testing.T) {
	h := NewHandler("s", func(context.Context, chat.Request) (string, error) { return "ok", nil })
	for name, tc := range map[string]struct {
		secret, body string
		want         int
	}{
		"success":      {"s", `{"message":"hi"}`, http.StatusOK},
		"wrong secret": {"x", `{"message":"hi"}`, http.StatusUnauthorized},
		"blank":        {"s", `{"message":" "}`, http.StatusUnprocessableEntity},
		"too long":     {"s", `{"message":"` + strings.Repeat("a", 1001) + `"}`, http.StatusUnprocessableEntity},
		"too much history": {
			"s",
			`{"message":"hi","history":[["q","a"],["q","a"],["q","a"],["q","a"],["q","a"],["q","a"]]}`,
			http.StatusUnprocessableEntity,
		},
	} {
		req := httptest.NewRequest(http.MethodPost, "/chat", strings.NewReader(tc.body))
		req.Header.Set("X-Internal-Secret", tc.secret)
		res := httptest.NewRecorder()
		h.ServeHTTP(res, req)
		if res.Code != tc.want {
			t.Errorf("%s: got %d, want %d", name, res.Code, tc.want)
		}
	}
}
