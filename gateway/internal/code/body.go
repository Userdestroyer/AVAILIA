package code

import (
	"bytes"
	"encoding/json"
)

// Тело запроса расширения: правим только то, что нужно шлюзу, остальное уходит провайдеру как есть.
type body map[string]any

func parseBody(raw []byte) (body, error) {
	var b body
	dec := json.NewDecoder(bytes.NewReader(raw))
	// Числа — как пришли: 0.7 не должен стать 0.69999…
	dec.UseNumber()
	return b, dec.Decode(&b)
}

func (b body) model() string {
	m, _ := b["model"].(string)
	return m
}

// withTools — агенту нужны инструменты (файлы, команды): модель без них не справится.
func (b body) withTools() bool {
	tools, _ := b["tools"].([]any)
	return len(tools) > 0
}

func (b body) streaming() bool {
	s, _ := b["stream"].(bool)
	return s
}

// withUsage: в стриме OpenAI-формата usage приходит, только если о нём попросить, — без него не посчитать цену.
func (b body) withUsage() {
	options, _ := b["stream_options"].(map[string]any)
	if options == nil {
		options = map[string]any{}
	}
	options["include_usage"] = true
	b["stream_options"] = options
}

var ephemeral = map[string]any{"type": "ephemeral"}

// cachePoints — точки кэша Claude, если клиент не поставил своих (Claude Code ставит сам — его не трогаем).
// Скользящий кэш: системный промпт и два последних сообщения юзера — следующий запрос читает почти всё из кэша.
// У Claude максимум 4 точки; ставим не больше 3.
func (b body) cachePoints(format string) {
	if format == formatMessages {
		if tools, ok := b["tools"].([]any); ok && len(tools) > 0 {
			if tool, ok := tools[len(tools)-1].(map[string]any); ok {
				tool["cache_control"] = ephemeral
			}
		}
		if system := markLast(b["system"]); system != nil {
			b["system"] = system
		}
		b.markUserMessages(1)
		return
	}

	// OpenAI-формат: системное сообщение и два последних сообщения юзера
	messages, _ := b["messages"].([]any)
	for _, m := range messages {
		if msg, ok := m.(map[string]any); ok && msg["role"] == "system" {
			if content := markLast(msg["content"]); content != nil {
				msg["content"] = content
			}
			break
		}
	}
	b.markUserMessages(2)
}

// markUserMessages ставит точку на последний блок n последних сообщений юзера.
func (b body) markUserMessages(n int) {
	messages, _ := b["messages"].([]any)
	for i := len(messages) - 1; i >= 0 && n > 0; i-- {
		msg, ok := messages[i].(map[string]any)
		if !ok || msg["role"] != "user" {
			continue
		}
		if content := markLast(msg["content"]); content != nil {
			msg["content"] = content
			n--
		}
	}
}

// markLast: строка → один текстовый блок с точкой; список блоков → точка на последнем текстовом
// или картинке. nil — ставить некуда.
func markLast(content any) []any {
	switch c := content.(type) {
	case string:
		if c == "" {
			return nil
		}
		return []any{map[string]any{"type": "text", "text": c, "cache_control": ephemeral}}
	case []any:
		for i := len(c) - 1; i >= 0; i-- {
			block, ok := c[i].(map[string]any)
			if !ok {
				continue
			}
			switch block["type"] {
			case "text", "image", "image_url", "tool_result":
				block["cache_control"] = ephemeral
				return c
			}
		}
	}
	return nil
}
