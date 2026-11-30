// Package code — шлюз для расширений в IDE (Cline, Roo, Claude Code…): OpenAI и Anthropic формат.
// Ключ AVAILIA (av_…) → Laravel проверяет ключ, лимит «Код» и модель → запрос уходит в Polza
// с ключом AVAILIA у провайдера → ответ идёт клиенту байт в байт, а usage снимается «на прослушке»
// и после ответа уходит в Laravel на учёт. Содержимое запросов и ответов нигде не сохраняется.
package code

import (
	"bytes"
	"context"
	"encoding/json"
	"errors"
	"fmt"
	"io"
	"log/slog"
	"net/http"
	"strings"
	"time"

	"availia/gateway/internal/config"
	"availia/gateway/internal/laravel"
	"availia/gateway/internal/stream"
)

const (
	formatChat     = stream.FormatChat
	formatMessages = stream.FormatMessages
	// Запрос агента с контекстом проекта — до десятков МБ (картинки, большие файлы)
	maxBody = 32 << 20
)

type Handler struct {
	Laravel  *laravel.Client
	Provider config.Provider
	// Клиент к провайдеру — без общего таймаута, стрим может идти минутами
	Upstream *http.Client
}

// Routes — адреса шлюза (снаружи — /gw/v1/…).
func (h *Handler) Routes(mux *http.ServeMux) {
	mux.HandleFunc("GET /v1/models", h.models)
	mux.HandleFunc("POST /v1/chat/completions", func(w http.ResponseWriter, r *http.Request) { h.proxy(w, r, formatChat, "/chat/completions", true) })
	mux.HandleFunc("POST /v1/messages", func(w http.ResponseWriter, r *http.Request) { h.proxy(w, r, formatMessages, "/messages", true) })
	// Подсчёт токенов Claude Code — бесплатный, в учёт не идёт
	mux.HandleFunc("POST /v1/messages/count_tokens", func(w http.ResponseWriter, r *http.Request) {
		h.proxy(w, r, formatMessages, "/messages/count_tokens", false)
	})
}

// apiKey — ключ AVAILIA: OpenAI-клиенты шлют Authorization: Bearer, Anthropic — x-api-key.
func apiKey(r *http.Request) string {
	if key := r.Header.Get("x-api-key"); key != "" {
		return key
	}
	key, _ := strings.CutPrefix(r.Header.Get("Authorization"), "Bearer ")
	return strings.TrimSpace(key)
}

func (h *Handler) models(w http.ResponseWriter, r *http.Request) {
	key := apiKey(r)
	if key == "" {
		writeError(w, formatChat, http.StatusUnauthorized, "Нужен ключ AVAILIA (av_…) — создайте во вкладке «Код».")
		return
	}
	data, err := h.Laravel.Models(r.Context(), key)
	if err != nil {
		h.refuse(w, formatChat, err)
		return
	}
	w.Header().Set("Content-Type", "application/json")
	w.Write(data)
}

func (h *Handler) proxy(w http.ResponseWriter, r *http.Request, format, path string, bill bool) {
	started := time.Now()

	key := apiKey(r)
	if key == "" {
		writeError(w, format, http.StatusUnauthorized, "Нужен ключ AVAILIA (av_…) — создайте во вкладке «Код».")
		return
	}

	raw, err := io.ReadAll(io.LimitReader(r.Body, maxBody+1))
	if err != nil || len(raw) > maxBody {
		writeError(w, format, http.StatusRequestEntityTooLarge, "Запрос больше 32 МБ.")
		return
	}
	b, err := parseBody(raw)
	if err != nil {
		writeError(w, format, http.StatusBadRequest, "Тело запроса — не JSON.")
		return
	}

	grant, err := h.Laravel.Authorize(r.Context(), key, b.model(), b.withTools())
	if err != nil {
		h.refuse(w, format, err)
		return
	}

	b["model"] = grant.Model
	if format == formatChat && b.streaming() {
		b.withUsage()
	}
	if grant.CachePoints && !bytes.Contains(raw, []byte(`"cache_control"`)) {
		b.cachePoints(format)
	}
	payload, _ := json.Marshal(b)

	req, err := http.NewRequestWithContext(r.Context(), http.MethodPost, strings.TrimRight(h.Provider.BaseURL, "/")+path, bytes.NewReader(payload))
	if err != nil {
		writeError(w, format, http.StatusInternalServerError, "Не удалось собрать запрос.")
		return
	}
	req.Header.Set("Content-Type", "application/json")
	req.Header.Set("Authorization", "Bearer "+h.Provider.APIKey)
	if accept := r.Header.Get("Accept"); accept != "" {
		req.Header.Set("Accept", accept)
	}
	if format == formatMessages {
		req.Header.Set("anthropic-version", firstNonEmpty(r.Header.Get("anthropic-version"), "2023-06-01"))
		if beta := r.Header.Get("anthropic-beta"); beta != "" {
			req.Header.Set("anthropic-beta", beta)
		}
	}

	report := laravel.CodeReport{APIKeyID: grant.APIKeyID, AIModelID: grant.AIModelID, Format: format, Status: "done"}
	defer func() {
		if !bill {
			return
		}
		report.DurationMs = time.Since(started).Milliseconds()
		// Учёт — после ответа и не на пути клиента; клиент мог уже уйти — контекст свой
		go func(report laravel.CodeReport) {
			ctx, cancel := context.WithTimeout(context.Background(), 30*time.Second)
			defer cancel()
			if err := h.Laravel.Report(ctx, report); err != nil {
				slog.Error("code usage report", "key", report.APIKeyID, "err", err)
			}
		}(report)
	}()

	resp, err := h.Upstream.Do(req)
	if err != nil {
		report.Status, report.Error = "failed", "провайдер недоступен: "+err.Error()
		if r.Context().Err() != nil {
			report.Status = "cancelled"
		}
		writeError(w, format, http.StatusBadGateway, "Провайдер недоступен, попробуйте ещё раз.")
		return
	}
	defer resp.Body.Close()

	for _, header := range []string{"Content-Type", "Cache-Control", "Retry-After"} {
		if value := resp.Header.Get(header); value != "" {
			w.Header().Set(header, value)
		}
	}
	// Буферизацию nginx — выключаем: токены должны идти сразу
	w.Header().Set("X-Accel-Buffering", "no")
	w.WriteHeader(resp.StatusCode)
	out := &flushWriter{w: w}
	out.flusher, _ = w.(http.Flusher)

	if resp.StatusCode >= 400 {
		data, _ := io.ReadAll(io.LimitReader(resp.Body, 1<<20))
		out.Write(data)
		report.Status, report.Error = "failed", fmt.Sprintf("провайдер ответил %d: %.200s", resp.StatusCode, data)
		return
	}

	tee := io.TeeReader(resp.Body, out)
	var readErr error
	if strings.HasPrefix(resp.Header.Get("Content-Type"), "text/event-stream") {
		var result stream.Result
		result, readErr = stream.Read(format, tee, func(stream.Chunk) {
			if report.TTFTMs == 0 {
				report.TTFTMs = time.Since(started).Milliseconds()
			}
		})
		report.Usage = result.Usage
		// После конца стрима провайдер мог дописать ещё что-то — клиенту отдаём всё
		if readErr == nil {
			_, readErr = io.Copy(out, resp.Body)
		}
	} else {
		data, err := io.ReadAll(tee)
		readErr = err
		var parsed struct {
			Usage json.RawMessage `json:"usage"`
		}
		if json.Unmarshal(data, &parsed) == nil {
			report.Usage = parsed.Usage
		}
	}

	if readErr != nil || out.err != nil {
		report.Status = "failed"
		if r.Context().Err() != nil || out.err != nil {
			// Клиент нажал «стоп» или ушёл: что успели узнать о расходе — в учёт
			report.Status = "cancelled"
		}
		report.Error = errorText(readErr, out.err)
	}
	if len(report.Usage) == 0 || string(report.Usage) == "null" || string(report.Usage) == "{}" {
		report.Usage = nil
	}
}

// refuse — отказ Laravel (ключ, лимит, модель) в формате клиента; Laravel недоступен — 503.
func (h *Handler) refuse(w http.ResponseWriter, format string, err error) {
	var refusal *laravel.Refusal
	if errors.As(err, &refusal) {
		writeError(w, format, refusal.Status, refusal.Message)
		return
	}
	slog.Error("code authorize", "err", err)
	writeError(w, format, http.StatusServiceUnavailable, "AVAILIA сейчас недоступна, попробуйте через минуту.")
}

// writeError — ошибка так, как её ждёт клиент: расширение покажет сообщение человеку.
func writeError(w http.ResponseWriter, format string, status int, message string) {
	kind := map[int]string{
		http.StatusUnauthorized:          "authentication_error",
		http.StatusNotFound:              "not_found_error",
		http.StatusTooManyRequests:       "rate_limit_error",
		http.StatusRequestEntityTooLarge: "request_too_large",
		http.StatusBadRequest:            "invalid_request_error",
		http.StatusUnprocessableEntity:   "invalid_request_error",
	}[status]
	if kind == "" {
		kind = "api_error"
	}

	var payload any = map[string]any{"error": map[string]any{"message": message, "type": kind, "code": status}}
	if format == formatMessages {
		payload = map[string]any{"type": "error", "error": map[string]any{"type": kind, "message": message}}
	}
	w.Header().Set("Content-Type", "application/json")
	w.WriteHeader(status)
	json.NewEncoder(w).Encode(payload)
}

// flushWriter — каждый кусок ответа сразу клиенту; ошибку записи (клиент ушёл) запоминает.
type flushWriter struct {
	w       http.ResponseWriter
	flusher http.Flusher
	err     error
}

func (f *flushWriter) Write(p []byte) (int, error) {
	if f.err != nil {
		return 0, f.err
	}
	n, err := f.w.Write(p)
	if err != nil {
		f.err = err
		return n, err
	}
	if f.flusher != nil {
		f.flusher.Flush()
	}
	return n, nil
}

func firstNonEmpty(values ...string) string {
	for _, v := range values {
		if v != "" {
			return v
		}
	}
	return ""
}

func errorText(errs ...error) string {
	for _, err := range errs {
		if err != nil {
			return err.Error()
		}
	}
	return ""
}
