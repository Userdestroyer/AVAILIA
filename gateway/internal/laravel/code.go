package laravel

import (
	"bytes"
	"context"
	"encoding/json"
	"fmt"
	"io"
	"net/http"
	"time"
)

// Grant — разрешение на запрос расширения: чей ключ, какая модель у провайдера, ставить ли точки кэша.
type Grant struct {
	UserID      int64  `json:"user_id"`
	APIKeyID    int64  `json:"api_key_id"`
	AIModelID   int64  `json:"ai_model_id"`
	Model       string `json:"model"`
	CachePoints bool   `json:"cache_points"`
}

// Refusal — Laravel отказал: статус и сообщение для расширения.
type Refusal struct {
	Status  int
	Message string
}

func (r *Refusal) Error() string { return r.Message }

// CodeReport — итог запроса расширения: только метаданные, без содержимого.
type CodeReport struct {
	APIKeyID   int64           `json:"api_key_id"`
	AIModelID  int64           `json:"ai_model_id"`
	Format     string          `json:"format"`
	Status     string          `json:"status"` // "done" | "failed" | "cancelled"
	Usage      json.RawMessage `json:"usage,omitempty"`
	Error      string          `json:"error,omitempty"`
	TTFTMs     int64           `json:"ttft_ms,omitempty"`
	DurationMs int64           `json:"duration_ms"`
}

// Authorize — можно ли этим ключом этот запрос и какая модель за ним стоит; tools — агенту нужны инструменты.
func (c *Client) Authorize(ctx context.Context, key, model string, tools bool) (Grant, error) {
	var grant Grant
	data, err := c.call(ctx, "/internal/code/authorize", map[string]any{"key": key, "model": model, "tools": tools})
	if err != nil {
		return grant, err
	}
	return grant, json.Unmarshal(data, &grant)
}

// Models — включённые модели в формате OpenAI (GET /v1/models).
func (c *Client) Models(ctx context.Context, key string) (json.RawMessage, error) {
	return c.call(ctx, "/internal/code/models", map[string]string{"key": key})
}

// Report — записать расход. Повторяет попытку: потерять учёт оплаченного запроса обидно.
func (c *Client) Report(ctx context.Context, report CodeReport) error {
	var err error
	for attempt := range 3 {
		if attempt > 0 {
			time.Sleep(time.Duration(attempt) * 500 * time.Millisecond)
		}
		if _, err = c.call(ctx, "/internal/code/usage", report); err == nil {
			return nil
		}
	}
	return err
}

func (c *Client) call(ctx context.Context, path string, payload any) (json.RawMessage, error) {
	body, err := json.Marshal(payload)
	if err != nil {
		return nil, err
	}

	req, err := http.NewRequestWithContext(ctx, http.MethodPost, c.BaseURL+path, bytes.NewReader(body))
	if err != nil {
		return nil, err
	}
	req.Header.Set("Content-Type", "application/json")
	req.Header.Set("Accept", "application/json")
	req.Header.Set("X-Gateway-Secret", c.Secret)

	resp, err := c.HTTP.Do(req)
	if err != nil {
		return nil, err
	}
	defer resp.Body.Close()

	data, err := io.ReadAll(io.LimitReader(resp.Body, 1<<20))
	if err != nil {
		return nil, err
	}

	switch {
	case resp.StatusCode == http.StatusOK:
		return data, nil
	case resp.StatusCode == http.StatusUnauthorized || resp.StatusCode == http.StatusNotFound ||
		resp.StatusCode == http.StatusUnprocessableEntity || resp.StatusCode == http.StatusTooManyRequests:
		var refusal struct {
			Message string `json:"message"`
		}
		json.Unmarshal(data, &refusal)
		return nil, &Refusal{Status: resp.StatusCode, Message: refusal.Message}
	default:
		return nil, fmt.Errorf("laravel ответил %d: %.300s", resp.StatusCode, data)
	}
}
