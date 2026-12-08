<?php

namespace Plinth\DeckCore\Core\Auth;

/**
 * Zero-dependency SVG graphic & jigsaw slider captcha service.
 * Challenges are HMAC-bound to the session and consumed before verification to block replay.
 */
class CaptchaService
{
    /** @var SessionStoreInterface */
    private $store;

    /** @var string */
    private $secret;

    public function __construct(SessionStoreInterface $store)
    {
        $this->store = $store;
        $secret = $store->get('deckcore.captcha.secret');
        if (!is_string($secret)) {
            $secret = bin2hex(random_bytes(32));
            $store->set('deckcore.captcha.secret', $secret);
        }
        $this->secret = $secret;
    }

    /** Evaluate an explicit challenge policy without silently accepting unknown policies. */
    public function required($policy = 'always', $failures = 0, $threshold = 3)
    {
        if (!in_array($policy, ['always', 'after_failures', 'off'], true)) {
            throw new \InvalidArgumentException('Unknown captcha policy');
        }
        return $policy === 'always' || ($policy === 'after_failures' && $failures >= $threshold);
    }

    /** Issue a two-minute graphic or jigsaw slider challenge. The answer is never stored in plaintext. */
    public function generate($mode = 'graphic', $graphicType = 'arithmetic')
    {
        if (!in_array($mode, ['graphic', 'slider'], true)) {
            throw new \InvalidArgumentException('Unsupported captcha mode');
        }
        $id = bin2hex(random_bytes(18));
        $payload = [
            'challengeId' => $id,
            'mode' => $mode,
            'expiresIn' => 120,
            'minDurationMs' => 350,
        ];

        if ($mode === 'slider') {
            $width = 320;
            $height = 124;
            $pieceSize = 44;
            $padLeft = 4;
            $padTop = 12;
            $boxSize = 60;
            $targetX = random_int(92, 246);
            $targetY = random_int(22, 62);
            $answer = (string) $targetX;
            $seed = random_int(0, 99999);
            $bgScene = $this->buildSliderScene($seed, $id, 'b');
            $pieceScene = $this->buildSliderScene($seed, $id, 'p');
            $jigsawPath = $this->jigsawPath($pieceSize);
            $clipId = 'dc_jig_' . substr($id, 0, 10);

            $bgSvg = '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 ' . $width . ' ' . $height . '"'
                . ' preserveAspectRatio="none" style="width:100%;height:100%;display:block;">'
                . $bgScene
                . '<g transform="translate(' . $targetX . ',' . $targetY . ')">'
                . '<path d="' . $jigsawPath . '" fill="rgba(15,23,42,0.56)"'
                . ' stroke="rgba(255,255,255,0.82)" stroke-width="1.6"/>'
                . '</g>'
                . '</svg>';

            $pieceSvg = '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 ' . $boxSize . ' ' . $boxSize . '"'
                . ' preserveAspectRatio="none" style="width:100%;height:100%;display:block;overflow:visible;">'
                . '<defs><clipPath id="' . $clipId . '">'
                . '<path d="' . $jigsawPath . '" transform="translate(' . $padLeft . ',' . $padTop . ')"/>'
                . '</clipPath></defs>'
                . '<g clip-path="url(#' . $clipId . ')">'
                . '<g transform="translate(' . ($padLeft - $targetX) . ',' . ($padTop - $targetY) . ')">'
                . $pieceScene
                . '</g></g>'
                . '<path d="' . $jigsawPath . '" transform="translate(' . $padLeft . ',' . $padTop . ')"'
                . ' fill="none" stroke="rgba(255,255,255,0.95)" stroke-width="1.8"/>'
                . '</svg>';

            $payload['svg'] = $bgSvg;
            $payload['pieceSvg'] = $pieceSvg;
            $payload['width'] = $width;
            $payload['height'] = $height;
            $payload['targetY'] = $targetY;
            $payload['pieceWidth'] = $pieceSize;
            $payload['pieceBoxSize'] = $boxSize;
            $payload['pieceOffsetX'] = $padLeft;
            $payload['pieceOffsetY'] = $padTop;
            $payload['tolerance'] = 6;
        } else {
            $a = random_int(1, 19);
            $b = random_int(1, 19);
            $answer = (string) ($a + $b);
            $label = $a . ' + ' . $b . ' = ?';
            if ($graphicType === 'alphanumeric') {
                $answer = strtoupper(substr(bin2hex(random_bytes(4)), 0, 5));
                $label = $answer;
            }
            $gradId = 'dc_bg_' . substr($id, 0, 8);
            $wave1 = random_int(8, 22);
            $wave2 = random_int(32, 48);
            $dotX1 = random_int(18, 60);
            $dotX2 = random_int(115, 165);
            $svg = '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 180 56"'
                . ' preserveAspectRatio="xMidYMid meet" style="width:100%;height:100%;display:block;">'
                . '<defs><linearGradient id="' . $gradId . '" x1="0%" y1="0%" x2="100%" y2="100%">'
                . '<stop offset="0%" stop-color="#f1f5f9"/>'
                . '<stop offset="100%" stop-color="#dbeafe"/>'
                . '</linearGradient></defs>'
                . '<rect width="180" height="56" rx="8" fill="url(#' . $gradId . ')"/>'
                . '<path d="M0 ' . $wave1 . ' Q 55 ' . ($wave2 - 12) . ', 115 ' . $wave1 . ' T 180 ' . $wave2 . '"'
                . ' fill="none" stroke="#94a3b8" stroke-width="1.3" opacity="0.55"/>'
                . '<path d="M0 ' . $wave2 . ' Q 70 ' . ($wave1 + 8) . ', 130 ' . $wave2 . ' T 180 ' . $wave1 . '"'
                . ' fill="none" stroke="#6366f1" stroke-width="1.1" opacity="0.32"/>'
                . '<circle cx="' . $dotX1 . '" cy="13" r="3" fill="#6366f1" opacity="0.18"/>'
                . '<circle cx="' . $dotX2 . '" cy="44" r="4" fill="#0f766e" opacity="0.16"/>'
                . '<text x="90" y="37" text-anchor="middle" font-size="25" font-weight="700"'
                . ' font-family="ui-monospace, SFMono-Regular, Menlo, monospace" fill="#0f172a">' . $label . '</text>'
                . '</svg>';

            $payload['svg'] = $svg;
            $payload['width'] = 180;
            $payload['height'] = 56;
            $payload['pieceWidth'] = 0;
            $payload['tolerance'] = 0;
        }

        $all = $this->store->get('deckcore.captcha.challenges', []);
        foreach ($all as $key => $challenge) {
            if ($challenge['expires'] < time()) {
                unset($all[$key]);
            }
        }
        $all = array_slice($all, -19, null, true);
        $all[$id] = [
            'mode' => $mode,
            'mac' => hash_hmac('sha256', $id . ':' . $answer, $this->secret),
            'expires' => time() + 120,
            'issued' => microtime(true),
        ];
        $this->store->set('deckcore.captcha.challenges', $all);

        return $payload;
    }

    /** Consume before checking to prevent guessing or replay, including failed attempts. */
    public function verify($id, $answer, $durationMs = 0)
    {
        $all = $this->store->get('deckcore.captcha.challenges', []);
        $challenge = isset($all[$id]) ? $all[$id] : null;
        unset($all[$id]);
        $this->store->set('deckcore.captcha.challenges', $all);
        if ($challenge === null || $challenge['expires'] < time() || !is_scalar($answer)) {
            return false;
        }
        if ($challenge['mode'] === 'slider') {
            $elapsed = (microtime(true) - $challenge['issued']) * 1000;
            if (!is_numeric($answer) || $durationMs < 350 || $durationMs > 120000 || $elapsed < 350) {
                return false;
            }
            for ($offset = -6; $offset <= 6; $offset++) {
                $candidate = (string) ((int) round((float) $answer) + $offset);
                if (hash_equals($challenge['mac'], hash_hmac('sha256', $id . ':' . $candidate, $this->secret))) {
                    return true;
                }
            }
            return false;
        }
        return hash_equals($challenge['mac'], hash_hmac('sha256', $id . ':' . strtoupper(trim((string) $answer)), $this->secret));
    }

    /**
     * Immediately verify a challenge (e.g. on slider release) and mint a 120s single-use proof token.
     * The underlying challenge is consumed on every attempt so failed drags cannot probe the target.
     *
     * @param string $id
     * @param mixed $answer
     * @param int $durationMs
     * @return array{verified:bool,captchaToken?:string}
     */
    public function preverify($id, $answer, $durationMs = 0)
    {
        if (!$this->verify($id, $answer, $durationMs)) {
            return ['verified' => false];
        }
        $token = bin2hex(random_bytes(24));
        $tokens = $this->store->get('deckcore.captcha.verified', []);
        $now = time();
        foreach ($tokens as $k => $exp) {
            if ($exp < $now) {
                unset($tokens[$k]);
            }
        }
        $tokens = array_slice($tokens, -9, null, true);
        $tokens[hash_hmac('sha256', $token, $this->secret)] = $now + 120;
        $this->store->set('deckcore.captcha.verified', $tokens);
        return ['verified' => true, 'captchaToken' => $token];
    }

    /** Atomically consume a single-use token minted by preverify(). */
    public function consumeVerifiedToken($token)
    {
        if (!is_string($token) || $token === '') {
            return false;
        }
        $tokens = $this->store->get('deckcore.captcha.verified', []);
        $hash = hash_hmac('sha256', $token, $this->secret);
        $exp = isset($tokens[$hash]) ? (int) $tokens[$hash] : 0;
        unset($tokens[$hash]);
        $this->store->set('deckcore.captcha.verified', $tokens);
        return $exp >= time();
    }

    /** Classic interlocking jigsaw tile path with top and right tabs. */
    private function jigsawPath($s)
    {
        $r = 7;
        $mid = (int) round($s / 2);
        return 'M 0 4 Q 0 0 4 0'
            . ' L ' . ($mid - $r) . ' 0'
            . ' C ' . ($mid - $r) . ' -9, ' . ($mid + $r) . ' -9, ' . ($mid + $r) . ' 0'
            . ' L ' . ($s - 4) . ' 0 Q ' . $s . ' 0 ' . $s . ' 4'
            . ' L ' . $s . ' ' . ($mid - $r)
            . ' C ' . ($s + 9) . ' ' . ($mid - $r) . ', ' . ($s + 9) . ' ' . ($mid + $r) . ', ' . $s . ' ' . ($mid + $r)
            . ' L ' . $s . ' ' . ($s - 4) . ' Q ' . $s . ' ' . $s . ' ' . ($s - 4) . ' ' . $s
            . ' L 4 ' . $s . ' Q 0 ' . $s . ' 0 ' . ($s - 4)
            . ' Z';
    }

    /** Procedural scenic artwork shared identically by background and clipped puzzle piece. */
    private function buildSliderScene($seed, $id, $suffix = '')
    {
        $palettes = [
            ['#1e1b4b', '#4338ca', '#fbbf24', '#312e81', '#1e293b', '#818cf8'],
            ['#042f2e', '#0f766e', '#fde68a', '#115e59', '#0f172a', '#2dd4bf'],
            ['#172554', '#1d4ed8', '#f97316', '#1e3a8a', '#0f172a', '#60a5fa'],
            ['#3b0764', '#7e22ce', '#f472b6', '#581c87', '#1e1b4b', '#c084fc'],
            ['#0c4a6e', '#0284c7', '#fef08a', '#075985', '#0f172a', '#38bdf8'],
        ];
        $p = $palettes[$seed % count($palettes)];
        $gid = 'dc_sky_' . substr($id, 0, 8) . ($suffix !== '' ? ('_' . $suffix) : '');
        $sunX = 50 + ($seed % 190);
        $sunY = 26 + (($seed >> 3) % 24);
        $peak1 = 70 + (($seed >> 2) % 65);
        $peak2 = 185 + (($seed >> 4) % 70);

        return '<defs><linearGradient id="' . $gid . '" x1="0%" y1="0%" x2="100%" y2="100%">'
            . '<stop offset="0%" stop-color="' . $p[0] . '"/>'
            . '<stop offset="100%" stop-color="' . $p[1] . '"/>'
            . '</linearGradient></defs>'
            . '<rect width="320" height="124" fill="url(#' . $gid . ')"/>'
            . '<circle cx="' . $sunX . '" cy="' . $sunY . '" r="26" fill="' . $p[2] . '" opacity="0.22"/>'
            . '<circle cx="' . $sunX . '" cy="' . $sunY . '" r="13" fill="' . $p[2] . '" opacity="0.88"/>'
            . '<circle cx="42" cy="24" r="1.5" fill="#ffffff" opacity="0.65"/>'
            . '<circle cx="152" cy="18" r="1.3" fill="#ffffff" opacity="0.55"/>'
            . '<circle cx="276" cy="26" r="1.6" fill="#ffffff" opacity="0.7"/>'
            . '<circle cx="230" cy="42" r="1.2" fill="#ffffff" opacity="0.45"/>'
            . '<path d="M0 124 L0 82 L' . $peak1 . ' 38 L164 88 L' . $peak2 . ' 42 L320 84 L320 124 Z" fill="' . $p[3] . '" opacity="0.88"/>'
            . '<path d="M0 124 L0 98 L88 64 L178 102 L262 66 L320 96 L320 124 Z" fill="' . $p[4] . '"/>'
            . '<path d="M0 108 Q 80 96, 160 108 T 320 104" fill="none" stroke="' . $p[5] . '" stroke-width="1.4" opacity="0.45"/>';
    }
}
