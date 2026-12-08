<?php

namespace Plinth\DeckCore\Core\Http;

/** Render authentication pages from sanitized presentation data without authentication or session side effects. */
final class AuthPageRenderer
{
    /**
     * @param string $returnUrl
     * @param string $error
     * @param string $formToken
     * @param bool $showFeishu
     * @param string $title
     * @param string $csrfToken Optional package token for strict write protection.
     * @return string
     */
    public static function credentialLoginHtml(
        $returnUrl,
        $error = '',
        $formToken = '',
        $showFeishu = false,
        $title = '登录 DeckCore',
        $csrfToken = ''
    ) {
        $escape = function ($value) {
            return htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        };
        $heading = $escape($title);
        $target = $escape($returnUrl);
        $token = $escape($formToken);
        $csrfHtml = $csrfToken === '' ? ''
            : '<input type="hidden" name="_csrf" value="' . $escape($csrfToken) . '">';
        $errorHtml = $error === '' ? '' : '<p class="error" role="alert">' . $escape($error) . '</p>';
        $feishuHtml = '';
        if ($showFeishu === true) {
            // A credential completion URL is reserved for password state, not an OAuth return target.
            $ssoReturn = $returnUrl;
            if (parse_url($ssoReturn, PHP_URL_PATH) === '/flowdesk/auth/complete') {
                $ssoReturn = '/flowdesk';
            }
            $ssoUrl = '/flowdesk/auth/login?provider=feishu&mode=page&return=' . rawurlencode($ssoReturn);
            $feishuHtml = '<a class="sso" href="' . $escape($ssoUrl) . '">飞书登录</a>';
        }
        return <<<HTML
<!doctype html>
<html lang="zh-CN">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="color-scheme" content="light dark">
    <title>{$heading}</title>
    <style>
        :root {
            --fd-bg: #f1f5f4;
            --fd-surface: #ffffff;
            --fd-text: #142d2b;
            --fd-muted: #526966;
            --fd-border: #bacdc9;
            --fd-accent: #096b60;
            --fd-error: #ae3025;
        }

        * {
            box-sizing: border-box;
        }

        body {
            min-height: 100vh;
            margin: 0;
            padding: 32px 20px;
            display: grid;
            place-items: center;
            background: var(--fd-bg);
            color: var(--fd-text);
            font-family: "Avenir Next", "PingFang SC", "Microsoft YaHei", sans-serif;
        }

        main {
            width: 100%;
            max-width: 420px;
            padding: clamp(24px, 6vw, 40px);
            border: 1px solid var(--fd-border);
            border-top: 4px solid var(--fd-accent);
            border-radius: 12px;
            background: var(--fd-surface);
        }

        h1 {
            margin: 0 0 12px;
            font-size: 26px;
            overflow-wrap: anywhere;
        }

        .intro {
            margin: 0 0 28px;
            color: var(--fd-muted);
            line-height: 1.6;
        }

        label {
            display: block;
            margin: 20px 0 8px;
            font-size: 14px;
            font-weight: 600;
        }

        input, button, .sso {
            width: 100%;
            min-height: 46px;
            padding: 12px;
            border: 1px solid var(--fd-border);
            border-radius: 6px;
            font: inherit;
        }

        input {
            background: var(--fd-surface);
            color: var(--fd-text);
        }

        button, .sso {
            display: block;
            margin-top: 24px;
            text-align: center;
            text-decoration: none;
            cursor: pointer;
        }

        button {
            background: var(--fd-accent);
            border-color: var(--fd-accent);
            color: #ffffff;
            font-weight: 600;
        }

        .sso {
            margin-top: 12px;
            color: var(--fd-accent);
            background: var(--fd-surface);
        }

        :focus-visible {
            outline: 3px solid var(--fd-accent);
            outline-offset: 3px;
        }

        .error {
            color: var(--fd-error);
            line-height: 1.6;
        }

        @media (prefers-color-scheme: dark) {
            :root {
                --fd-bg: #101e1c;
                --fd-surface: #172c29;
                --fd-text: #e7f0ee;
                --fd-muted: #b4c8c4;
                --fd-border: #56716a;
                --fd-accent: #168373;
                --fd-error: #ffb4a9;
            }

            .sso {
                color: var(--fd-text);
            }
        }
    </style>
</head>
<body>
    <main>
        <h1>{$heading}</h1>
        <p class="intro">使用你的账号，安全进入工作空间。</p>
        {$errorHtml}
        <form method="post" action="/flowdesk/auth/credentials">
            <input type="hidden" name="return" value="{$target}">
            <input type="hidden" name="_token" value="{$token}">
            {$csrfHtml}
            <label for="username">用户名</label>
            <input
                id="username"
                name="username"
                autocomplete="username"
                required
                autofocus
            >
            <label for="password">密码</label>
            <input
                id="password"
                type="password"
                name="password"
                autocomplete="current-password"
                required
            >
            <button type="submit">登录</button>
        </form>
        {$feishuHtml}
    </main>
</body>
</html>
HTML;
    }

    /**
     * @param string $message
     * @param string $retryUrl
     * @return string
     */
    public static function errorHtml($message, $retryUrl)
    {
        $escape = function ($value) {
            return htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8');
        };
        $safeMessage = $escape($message);
        $safeRetry = $escape($retryUrl);
        $html = <<<HTML
<!doctype html>
<html lang="zh-CN">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>登录提示</title>
    <style>
        body {
            margin: 0;
            min-height: 100vh;
            display: grid;
            place-items: center;
            background: #f4f6f8;
            color: #1f2937;
            font-family: "PingFang SC", sans-serif;
        }

        main {
            box-sizing: border-box;
            width: min(380px, calc(100vw - 40px));
            padding: 28px;
            background: #fff;
            border: 1px solid #dfe3e8;
            border-radius: 10px;
            text-align: center;
        }

        h1 {
            font-size: 18px;
        }

        p {
            line-height: 1.6;
            overflow-wrap: anywhere;
        }

        a {
            display: inline-block;
            padding: 10px 20px;
            border-radius: 6px;
            background: #0f766e;
            color: #fff;
            text-decoration: none;
        }
    </style>
</head>
<body>
    <main>
        <h1>登录未完成</h1>
        <p>{$safeMessage}</p>
        <a href="{$safeRetry}">重新登录</a>
    </main>
</body>
</html>
HTML;
        return $html;
    }

    /**
     * @param string $origin
     * @return string
     */
    public static function popupCompleteHtml($origin)
    {
        $targetOrigin = json_encode($origin, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT);
        return <<<HTML
<!doctype html>
<html>
<head>
    <meta charset="utf-8">
    <title>登录成功</title>
    <style>
        body {
            font-family: Arial, sans-serif;
            padding: 32px;
        }
    </style>
</head>
<body>
    登录成功，此窗口将自动关闭。
    <script>
        if (window.opener) {
            window.opener.postMessage({
                type: "flowdesk-auth-restored"
            }, {$targetOrigin});
        }
        window.close();
    </script>
</body>
</html>
HTML;
    }
}
