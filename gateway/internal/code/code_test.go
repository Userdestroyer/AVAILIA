package code

import (
	"encoding/json"
	"io"
	"net/http"
	"net/http/httptest"
	"strings"
	"sync"
	"testing"
	"time"

	"availia/gateway/internal/config"
	"availia/gateway/internal/laravel"
)

func TestCachePoints(t *testing.T) {
	cases := map[string]struct {
		format string
		body   string
		want   string
	}{
		// OpenAI-формат (Cline): системный промпт и два последних сообщения юзера
		"chat": {formatChat,
			`{"messages":[{"role":"system","content":"S"},{"role":"user","content":"u1"},{"role":"assistant","content":"a"},{"role":"user","content":"u2"},{"role":"user","content":[{"type":"text","text":"u3"}]}]}`,
			`{"messages":[{"content":[{"cache_control":{"type":"ephemeral"},"text":"S","type":"text"}],"role":"system"},{"content":"u1","role":"user"},{"content":"a","role":"assistant"},{"content":[{"cache_control":{"type":"ephemeral"},"text":"u2","type":"text"}],"role":"user"},{"content":[{"cache_control":{"type":"ephemeral"},"text":"u3","type":"text"}],"role":"user"}]}`},
		// Anthropic: последний инструмент, системный промпт, последнее сообщение юзера
		"messages": {formatMessages,
			`{"tools":[{"name":"a"},{"name":"b"}],"system":"S","messages":[{"role":"user","content":"u1"},{"role":"user","content":[{"type":"tool_result","content":"r"}]}]}`,
			`{"messages":[{"content":"u1","role":"user"},{"content":[{"cache_control":{"type":"ephemeral"},"content":"r","type":"tool_result"}],"role":"user"}],"system":[{"cache_control":{"type":"ephemeral"},"text":"S","type":"text"}],"tools":[{"name":"a"},{"cache_control":{"type":"ephemeral"},"name":"b"}]}`},
	}

	for name, c := range cases {
		t.Run(name, func(t *testing.T) {
			b, err := parseBody([]byte(c.body))
			if err != nil {
				t.Fatal(err)
			}
			b.cachePoints(c.format)
			got, _ := json.Marshal(b)
			if string(got) != c.want {
				t.Errorf("\n got %s\nwant %s", got, c.want)
			}
		})
	}
}

// fakes: Laravel (проверка ключа, учёт) и Polza (стрим) — как в docker-сети.
func fakes(t *testing.T, polza http.HandlerFunc) (*Handler, func() []laravel.CodeReport) {
	t.Helper()
	var mu sync.Mutex
	var reports []laravel.CodeReport

	lara := httptest.NewServer(http.HandlerFunc(func(w http.ResponseWriter, r *http.Request) {
		var in map[string]any
		json.NewDecoder(r.Body).Decode(&in)
		switch r.URL.Path {
		case "/internal/code/authorize":
			if in["key"] != "av_good" {
				w.WriteHeader(http.StatusUnauthorized)
				w.Write([]byte(`{"message":"Ключ AVAILIA не найден"}`))
				return
			}
			w.Write([]byte(`{"user_id":1,"api_key_id":7,"ai_model_id":3,"model":"anthropic/claude-sonnet-5.5","cache_points":true}`))
		case "/internal/code/usage":
			raw, _ := json.Marshal(in)
			var report laravel.CodeReport
			json.Unmarshal(raw, &report)
			mu.Lock()
			reports = append(reports, report)
			mu.Unlock()
			w.Write([]byte(`{"id":1}`))
		}
	}))
	upstream := httptest.NewServer(polza)
	t.Cleanup(func() { lara.Close(); upstream.Close() })

	h := &Handler{
		Laravel:  &laravel.Client{BaseURL: lara.URL, Secret: "s", HTTP: lara.Client()},
		Provider: config.Provider{BaseURL: upstream.URL, APIKey: "polza-key"},
		Upstream: upstream.Client(),
	}
	return h, func() []laravel.CodeReport {
		// Учёт уходит фоном после ответа
		for range 50 {
			mu.Lock()
			n := len(reports)
			mu.Unlock()
			if n > 0 {
				break
			}
			time.Sleep(10 * time.Millisecond)
		}
		mu.Lock()
		defer mu.Unlock()
		return reports
	}
}

func TestStreamPassesThroughAndReportsUsage(t *testing.T) {
	const sse = "data: {\"choices\":[{\"delta\":{\"content\":\"Привет\"}}]}\n\n" +
		"data: {\"choices\":[],\"usage\":{\"prompt_tokens\":120,\"completion_tokens\":5,\"cost_rub\":0.42}}\n\n" +
		"data: [DONE]\n\n"
	var sent map[string]any
	var auth string

	h, reports := fakes(t, func(w http.ResponseWriter, r *http.Request) {
		auth = r.Header.Get("Authorization")
		json.NewDecoder(r.Body).Decode(&sent)
		w.Header().Set("Content-Type", "text/event-stream")
		io.WriteString(w, sse)
	})
	mux := http.NewServeMux()
	h.Routes(mux)

	req := httptest.NewRequest(http.MethodPost, "/v1/chat/completions", strings.NewReader(`{"model":"claude-sonnet-5-5","stream":true,"messages":[{"role":"user","content":"hi"}]}`))
	req.Header.Set("Authorization", "Bearer av_good")
	rec := httptest.NewRecorder()
	mux.ServeHTTP(rec, req)

	// Клиенту — ответ провайдера байт в байт
	if rec.Code != http.StatusOK || rec.Body.String() != sse {
		t.Fatalf("клиент получил %d %q", rec.Code, rec.Body.String())
	}
	// Провайдеру — модель AVAILIA, ключ провайдера (не ключ юзера), usage в стриме и точка кэша для Claude
	if auth != "Bearer polza-key" || sent["model"] != "anthropic/claude-sonnet-5.5" {
		t.Fatalf("провайдеру ушло %q %v", auth, sent["model"])
	}
	if sent["stream_options"].(map[string]any)["include_usage"] != true {
		t.Fatal("нет include_usage")
	}
	if !strings.Contains(mustJSON(sent["messages"]), "cache_control") {
		t.Fatal("нет точки кэша")
	}

	got := reports()
	if len(got) != 1 || got[0].Status != "done" || got[0].APIKeyID != 7 || !strings.Contains(string(got[0].Usage), `"cost_rub":0.42`) {
		t.Fatalf("учёт: %+v", got)
	}
}

func TestRefusalInClientFormat(t *testing.T) {
	h, reports := fakes(t, func(w http.ResponseWriter, r *http.Request) { t.Fatal("до провайдера дойти не должно") })
	mux := http.NewServeMux()
	h.Routes(mux)

	req := httptest.NewRequest(http.MethodPost, "/v1/messages", strings.NewReader(`{"model":"claude-sonnet-5-5","messages":[]}`))
	req.Header.Set("x-api-key", "av_bad")
	rec := httptest.NewRecorder()
	mux.ServeHTTP(rec, req)

	// Anthropic-клиент получает ошибку в своём формате — Claude Code покажет сообщение
	if rec.Code != http.StatusUnauthorized || !strings.Contains(rec.Body.String(), `"type":"authentication_error"`) || !strings.Contains(rec.Body.String(), "Ключ AVAILIA не найден") {
		t.Fatalf("%d %s", rec.Code, rec.Body.String())
	}
	if len(reports()) != 0 {
		t.Fatal("отказ не учитывается")
	}
}

func mustJSON(v any) string {
	raw, _ := json.Marshal(v)
	return string(raw)
}
