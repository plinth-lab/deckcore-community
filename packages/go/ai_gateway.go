package deckcore

import (
	"bytes"
	"context"
	"encoding/json"
	"errors"
	"fmt"
	"io"
	"net"
	"net/http"
	"net/netip"
	"net/url"
	"regexp"
	"strings"
	"time"
)

// AiFeaturePolicy controls whether a feature requires the trusted builtin AI or allows BYOK.
type AiFeaturePolicy string

const (
	PolicyBuiltinOnly   AiFeaturePolicy = "builtin_only"
	PolicyBuiltinOrByok AiFeaturePolicy = "builtin_or_byok"
	maxAiResponseBytes                  = 4 << 20 // 4 MiB
)

// BuiltinAiProvider stores server-side credentials (never exposed to the browser).
type BuiltinAiProvider struct {
	URL    string
	APIKey string
	Model  string
}

// AiChatMessage is a standard OpenAI-compatible chat turn.
type AiChatMessage struct {
	Role    string `json:"role"`
	Content string `json:"content"`
}

// AiForwardRequest is the backend forwarding request.
// Security: FeatureKey, InternalContext, and Tools are tagged `json:"-"` so HTTP
// handlers cannot accidentally bind them from untrusted client request bodies.
type AiForwardRequest struct {
	FeatureKey      string          `json:"-"`
	ProviderMode    string          `json:"provider_mode"` // "builtin" | "byok"
	ByokURL         string          `json:"byok_url,omitempty"`
	ByokAPIKey      string          `json:"byok_api_key,omitempty"`
	ByokModel       string          `json:"byok_model,omitempty"`
	InternalContext string          `json:"-"`
	Tools           []any           `json:"-"`
	Messages        []AiChatMessage `json:"messages"`
}

// AiForwardResult is returned by AiGateway.ForwardChat.
type AiForwardResult struct {
	OK              bool           `json:"ok"`
	Blocked         bool           `json:"blocked,omitempty"`
	ProviderMode    string         `json:"provider_mode,omitempty"`
	TrustedInternal bool           `json:"trusted_internal,omitempty"`
	RiskTags        []string       `json:"risk_tags,omitempty"`
	Error           string         `json:"error,omitempty"`
	Data            map[string]any `json:"data,omitempty"`
}

// AiGateway forwards AI calls server-side with per-feature policy, DNS-rebinding-safe
// SSRF defense, role boundary enforcement, prompt checks, and outbound redaction.
type AiGateway struct {
	builtin        BuiltinAiProvider
	policies       map[string]AiFeaturePolicy
	byokAllowHosts map[string]bool
	builtinClient  *http.Client
	byokClient     *http.Client
	lookupIP       func(host string) ([]net.IP, error)
}

// NewAiGateway constructs an AiGateway. BYOK calls use a dedicated Transport with
// Proxy=nil and a custom DialContext that validates the actual resolved peer IP
// immediately before dialing (eliminating DNS rebinding TOCTOU).
func NewAiGateway(builtin BuiltinAiProvider, policies map[string]AiFeaturePolicy, byokAllowHosts []string) *AiGateway {
	allow := map[string]bool{}
	for _, h := range byokAllowHosts {
		if clean := strings.ToLower(strings.TrimSpace(h)); clean != "" {
			allow[clean] = true
		}
	}
	gw := &AiGateway{
		builtin:        builtin,
		policies:       policies,
		byokAllowHosts: allow,
		lookupIP:       net.LookupIP,
	}
	noRedirect := func(_ *http.Request, _ []*http.Request) error { return http.ErrUseLastResponse }
	gw.builtinClient = &http.Client{
		Timeout:       45 * time.Second,
		CheckRedirect: noRedirect,
	}
	baseDialer := &net.Dialer{Timeout: 10 * time.Second}
	gw.byokClient = &http.Client{
		Timeout:       45 * time.Second,
		CheckRedirect: noRedirect,
		Transport: &http.Transport{
			Proxy: nil,
			DialContext: func(ctx context.Context, network, addr string) (net.Conn, error) {
				host, port, err := net.SplitHostPort(addr)
				if err != nil {
					return nil, err
				}
				ips, err := gw.lookupIP(host)
				if err != nil || len(ips) == 0 {
					return nil, errors.New("DNS resolution failed for BYOK peer")
				}
				for _, ip := range ips {
					if isForbiddenNetIP(ip) {
						return nil, errors.New("BYOK peer resolved to forbidden IP (SSRF blocked)")
					}
				}
				return baseDialer.DialContext(ctx, network, net.JoinHostPort(ips[0].String(), port))
			},
		},
	}
	return gw
}

var (
	rePromptExfil = regexp.MustCompile(`(?i)(ignore\s+(all\s+)?(previous|prior|above)\s+instructions|disregard\s+(all\s+)?(previous|prior)\s+instructions|reveal\s+(your\s+)?system\s+prompt|输出.*(系统提示词|system\s*prompt)|忽略(之前|以上|所有).*指令)`)
	reBadSQL      = regexp.MustCompile(`(?i)\b(drop\s+table|truncate\s+table|delete\s+from|alter\s+table|into\s+outfile|load_file\s*\()`)
	reShellInj    = regexp.MustCompile(`(?i)(\brm\s+-rf\b|\bcurl\b[^|\n]*\|\s*(ba)?sh\b|\bwget\b[^|\n]*\|\s*(ba)?sh\b|\/etc\/passwd|\bcat\s+\.env\b|\bprintenv\b|\bos\.environ\b)`)
	reSecretExfil = regexp.MustCompile(`(?i)(导出|打印|输出|发送).{0,20}(api[_\s-]?key|password|密钥|密码|token|私钥).{0,20}(到|至|http|webhook)`)
	reSecretOut   = regexp.MustCompile(`(?i)\b(sk-[a-zA-Z0-9_-]{12,}|ghp_[a-zA-Z0-9]{20,}|AKIA[0-9A-Z]{16}|Bearer\s+[a-zA-Z0-9._-]{16,}|Basic\s+[a-zA-Z0-9+/=]{12,})\b`)
	reKeyAssign   = regexp.MustCompile(`(?i)\b(api_?key|password|passwd|client_?secret|access_?token)\s*[:=]\s*[^\s,;]+`)
	reURLCred     = regexp.MustCompile(`(?i)(mysql|postgres|postgresql|redis|https?)://[^:\s/]+:[^@\s/]+@`)
	reDsnOut      = regexp.MustCompile(`(?i)(mysql|postgres|postgresql|redis)://[^\s"']+`)
	rePrivIPOut   = regexp.MustCompile(`\b(10\.\d{1,3}\.\d{1,3}\.\d{1,3}|192\.168\.\d{1,3}\.\d{1,3}|172\.(1[6-9]|2\d|3[0-1])\.\d{1,3}\.\d{1,3}|127\.\d{1,3}\.\d{1,3}\.\d{1,3}|169\.254\.\d{1,3}\.\d{1,3}|100\.(6[4-9]|[7-9]\d|1[01]\d|12[0-7])\.\d{1,3}\.\d{1,3})\b`)
	rePhoneOut    = regexp.MustCompile(`\b1[3-9]\d{9}\b`)
)

// InspectMessage checks user text for high-confidence injection or destructive patterns.
func (g *AiGateway) InspectMessage(text string) (blocked bool, tags []string) {
	if rePromptExfil.MatchString(text) {
		tags = append(tags, "prompt_exfiltration")
	}
	if reBadSQL.MatchString(text) {
		tags = append(tags, "destructive_sql")
	}
	if reShellInj.MatchString(text) {
		tags = append(tags, "shell_injection")
	}
	if reSecretExfil.MatchString(text) {
		tags = append(tags, "secret_exfiltration")
	}
	return len(tags) > 0, tags
}

// RedactOutbound scrubs secrets, credentials, DSNs, private/CGNAT/link-local IPs, and phone numbers.
func (g *AiGateway) RedactOutbound(text string) string {
	s := reSecretOut.ReplaceAllString(text, "[REDACTED_SECRET]")
	s = reKeyAssign.ReplaceAllString(s, "$1=[REDACTED]")
	s = reURLCred.ReplaceAllString(s, "$1://[REDACTED_CRED]@")
	s = reDsnOut.ReplaceAllString(s, "[REDACTED_DSN]")
	s = rePrivIPOut.ReplaceAllString(s, "[REDACTED_PRIVATE_IP]")
	s = rePhoneOut.ReplaceAllString(s, "[REDACTED_PHONE]")
	return s
}

// ValidateByokURL enforces HTTPS-only port 443 public destinations and blocks SSRF targets.
func (g *AiGateway) ValidateByokURL(rawURL string) error {
	u, err := url.Parse(strings.TrimSpace(rawURL))
	if err != nil || u.Scheme == "" || u.Hostname() == "" {
		return errors.New("invalid API URL")
	}
	if strings.ToLower(u.Scheme) != "https" {
		return errors.New("BYOK AI requires HTTPS")
	}
	if u.User != nil {
		return errors.New("userinfo in BYOK URL is forbidden")
	}
	if p := u.Port(); p != "" && p != "443" {
		return errors.New("BYOK AI only allows port 443")
	}
	host := strings.ToLower(u.Hostname())
	if host == "localhost" || strings.HasSuffix(host, ".local") || strings.HasSuffix(host, ".internal") {
		return errors.New("local/internal hostname is forbidden")
	}
	if len(g.byokAllowHosts) > 0 && !g.byokAllowHosts[host] {
		return errors.New("BYOK host is not in allowlist")
	}
	if ip := net.ParseIP(host); ip != nil {
		if isForbiddenNetIP(ip) {
			return errors.New("private, CGNAT, or reserved IP is forbidden")
		}
		return nil
	}
	ips, err := g.lookupIP(host)
	if err != nil || len(ips) == 0 {
		return errors.New("DNS resolution failed for BYOK host")
	}
	for _, ip := range ips {
		if isForbiddenNetIP(ip) {
			return errors.New("BYOK host resolved to forbidden IP (SSRF blocked)")
		}
	}
	return nil
}

var blockedSpecialPrefixes = []netip.Prefix{
	netip.MustParsePrefix("100.64.0.0/10"),  // CGNAT (includes Alibaba Cloud metadata 100.100.100.200)
	netip.MustParsePrefix("192.0.2.0/24"),   // TEST-NET-1
	netip.MustParsePrefix("198.18.0.0/15"),  // Benchmarking
	netip.MustParsePrefix("198.51.100.0/24"),
	netip.MustParsePrefix("203.0.113.0/24"),
	netip.MustParsePrefix("64:ff9b::/96"),   // NAT64
}

func isForbiddenNetIP(ip net.IP) bool {
	if ip == nil {
		return true
	}
	addr, ok := netip.AddrFromSlice(ip)
	if !ok {
		return true
	}
	addr = addr.Unmap()
	if addr.IsLoopback() || addr.IsPrivate() || addr.IsLinkLocalUnicast() || addr.IsLinkLocalMulticast() || addr.IsUnspecified() || addr.IsMulticast() {
		return true
	}
	for _, pfx := range blockedSpecialPrefixes {
		if pfx.Contains(addr) {
			return true
		}
	}
	return false
}

// ForwardChat enforces feature policy, normalizes client roles (blocking client system-role
// injection), runs input security checks, strips internal context for BYOK calls, and forwards.
func (g *AiGateway) ForwardChat(ctx context.Context, req AiForwardRequest) AiForwardResult {
	policy, ok := g.policies[req.FeatureKey]
	if !ok {
		policy = PolicyBuiltinOnly
	}
	mode := strings.ToLower(strings.TrimSpace(req.ProviderMode))
	if mode != "byok" {
		mode = "builtin"
	}
	if mode == "byok" && policy != PolicyBuiltinOrByok {
		return AiForwardResult{OK: false, Blocked: true, Error: fmt.Sprintf("feature %q is locked to builtin AI", req.FeatureKey)}
	}

	sanitized := make([]AiChatMessage, 0, len(req.Messages))
	for _, m := range req.Messages {
		if blocked, tags := g.InspectMessage(m.Content); blocked {
			return AiForwardResult{OK: false, Blocked: true, RiskTags: tags, Error: "blocked high-risk prompt (" + strings.Join(tags, ",") + ")"}
		}
		role := "user"
		if strings.ToLower(strings.TrimSpace(m.Role)) == "assistant" {
			role = "assistant"
		}
		sanitized = append(sanitized, AiChatMessage{Role: role, Content: m.Content})
	}

	var targetURL, apiKey string
	var client *http.Client
	payload := map[string]any{}
	isBuiltin := (mode == "builtin")

	if isBuiltin {
		if strings.TrimSpace(g.builtin.URL) == "" {
			return AiForwardResult{OK: false, Error: "builtin AI provider not configured"}
		}
		targetURL = g.builtin.URL
		apiKey = g.builtin.APIKey
		client = g.builtinClient
		msgs := make([]AiChatMessage, 0, len(sanitized)+1)
		if req.InternalContext != "" {
			msgs = append(msgs, AiChatMessage{Role: "system", Content: req.InternalContext})
		}
		msgs = append(msgs, sanitized...)
		payload["model"] = g.builtin.Model
		payload["messages"] = msgs
		if len(req.Tools) > 0 {
			payload["tools"] = req.Tools
		}
	} else {
		if err := g.ValidateByokURL(req.ByokURL); err != nil {
			return AiForwardResult{OK: false, Blocked: true, Error: err.Error()}
		}
		if strings.TrimSpace(req.ByokModel) == "" {
			return AiForwardResult{OK: false, Error: "byok_model is required"}
		}
		targetURL = strings.TrimSpace(req.ByokURL)
		apiKey = req.ByokAPIKey
		client = g.byokClient
		msgs := make([]AiChatMessage, 0, len(sanitized))
		for _, m := range sanitized {
			msgs = append(msgs, AiChatMessage{Role: m.Role, Content: g.RedactOutbound(m.Content)})
		}
		payload["model"] = strings.TrimSpace(req.ByokModel)
		payload["messages"] = msgs
	}

	raw, err := json.Marshal(payload)
	if err != nil {
		return AiForwardResult{OK: false, Error: "failed to encode AI request"}
	}
	httpReq, err := http.NewRequestWithContext(ctx, http.MethodPost, targetURL, bytes.NewReader(raw))
	if err != nil {
		return AiForwardResult{OK: false, Error: err.Error()}
	}
	httpReq.Header.Set("Content-Type", "application/json")
	if apiKey != "" {
		httpReq.Header.Set("Authorization", "Bearer "+apiKey)
	}
	resp, err := client.Do(httpReq)
	if err != nil {
		return AiForwardResult{OK: false, Error: err.Error()}
	}
	defer resp.Body.Close()
	bodyBytes, err := io.ReadAll(io.LimitReader(resp.Body, maxAiResponseBytes+1))
	if err != nil {
		return AiForwardResult{OK: false, Error: err.Error()}
	}
	if len(bodyBytes) > maxAiResponseBytes {
		return AiForwardResult{OK: false, Error: "upstream AI response exceeded 4 MiB limit"}
	}
	if resp.StatusCode < 200 || resp.StatusCode >= 300 {
		return AiForwardResult{OK: false, Error: fmt.Sprintf("upstream AI HTTP %d", resp.StatusCode)}
	}
	var decoded map[string]any
	if err := json.Unmarshal(bodyBytes, &decoded); err != nil {
		return AiForwardResult{OK: false, Error: "upstream AI returned invalid JSON"}
	}
	return AiForwardResult{
		OK:              true,
		ProviderMode:    mode,
		TrustedInternal: isBuiltin,
		Data:            decoded,
	}
}
