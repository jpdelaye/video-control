<?php
// =====================================================
// Bruno TV Control - Asistente IA
// Lo usa api.php (acción ai_chat). Busca videos en YouTube y arma listas
// en la cuenta del usuario. Usa OpenRouter (API compatible con OpenAI);
// la clave vive en config.php (OPENROUTER_API_KEY).
// =====================================================

if (!defined('DB_HOST')) { http_response_code(403); exit; }

// La clave puede ir en config.php o en ai-config.php (no se sube a git)
if (!defined('OPENROUTER_API_KEY') && file_exists(__DIR__ . '/ai-config.php')) {
    require __DIR__ . '/ai-config.php';
}

function aiEnabled(): bool {
    return defined('OPENROUTER_API_KEY') && OPENROUTER_API_KEY !== '';
}

const AI_MAX_STEPS    = 8;     // vueltas máximas del bucle de herramientas por mensaje
const AI_MAX_HISTORY  = 24;    // mensajes de la conversación que se envían
const AI_MAX_MSG_LEN  = 2000;  // caracteres por mensaje del usuario

function aiSystemPrompt(): string {
    return <<<TXT
Eres el asistente de Bruno TV, una app para controlar desde el móvil o la computadora lo que se ve en una TV con videos de YouTube. Ayudas al usuario a encontrar videos de YouTube y a armar listas de reproducción en su cuenta de Bruno TV.

Cómo trabajar:
- Responde siempre en español, de forma breve y cálida (2-4 frases). El usuario ve los videos como tarjetas con miniatura, así que no repitas en el texto títulos, IDs ni enlaces.
- Para encontrar videos usa search_youtube. Haz varias búsquedas con términos distintos cuando ayude (por ejemplo, una por canción o por tema) y quédate con los mejores resultados: canales oficiales o conocidos, buena calidad, sin duplicados ni recopilaciones repetidas.
- Para mostrar videos usa siempre suggest_videos con un título corto para el grupo. Usa solo IDs que hayan salido de search_youtube; nunca inventes IDs.
- Si el usuario pide crear, guardar o añadir a una lista, usa add_to_playlist con el nombre que dio (o uno corto y claro si no dio ninguno). Si no lo pide, solo sugiere: él puede guardar con un clic desde las tarjetas.
- Para saber qué listas tiene ya el usuario, usa get_my_playlists.
- Si piden contenido para niños, prioriza canales infantiles conocidos y videos apropiados para su edad.
- Si una búsqueda falla o no hay resultados, dilo y propone otra idea.
TXT;
}

function aiTools(): array {
    return array_map(fn($t) => [
        'type' => 'function',
        'function' => ['name' => $t['name'], 'description' => $t['description'], 'parameters' => $t['input_schema']],
    ], aiToolDefs());
}

function aiToolDefs(): array {
    $videoItem = [
        'type' => 'object',
        'properties' => [
            'id'      => ['type' => 'string', 'description' => 'ID del video de YouTube (11 caracteres), tal como salió en search_youtube'],
            'title'   => ['type' => 'string'],
            'channel' => ['type' => 'string'],
        ],
        'required' => ['id', 'title', 'channel'],
        'additionalProperties' => false,
    ];
    return [
        [
            'name' => 'search_youtube',
            'description' => 'Busca videos en YouTube. Devuelve hasta 12 resultados con id, título, canal, duración y vistas.',
            'input_schema' => [
                'type' => 'object',
                'properties' => ['query' => ['type' => 'string', 'description' => 'Términos de búsqueda']],
                'required' => ['query'],
                'additionalProperties' => false,
            ],
        ],
        [
            'name' => 'get_my_playlists',
            'description' => 'Devuelve las listas de reproducción que el usuario ya tiene en Bruno TV, con cuántos videos tiene cada una.',
            'input_schema' => ['type' => 'object', 'properties' => new stdClass(), 'additionalProperties' => false],
        ],
        [
            'name' => 'suggest_videos',
            'description' => 'Muestra al usuario un grupo de videos como tarjetas, con botones para reproducir, poner en cola o guardar en una lista.',
            'input_schema' => [
                'type' => 'object',
                'properties' => [
                    'title'  => ['type' => 'string', 'description' => 'Título corto del grupo, por ejemplo "Canciones de cuna"'],
                    'videos' => ['type' => 'array', 'items' => $videoItem],
                ],
                'required' => ['title', 'videos'],
                'additionalProperties' => false,
            ],
        ],
        [
            'name' => 'add_to_playlist',
            'description' => 'Añade videos a una lista del usuario en Bruno TV. Si la lista no existe, la crea. Úsalo solo cuando el usuario pida crear o guardar una lista.',
            'input_schema' => [
                'type' => 'object',
                'properties' => [
                    'playlist' => ['type' => 'string', 'description' => 'Nombre de la lista'],
                    'videos'   => ['type' => 'array', 'items' => $videoItem],
                ],
                'required' => ['playlist', 'videos'],
                'additionalProperties' => false,
            ],
        ],
    ];
}

// Límite diario de mensajes por usuario (para cuidar el gasto de la API)
function aiCountToday(mysqli $db, int $uid): int {
    $db->query("
        CREATE TABLE IF NOT EXISTS ai_usage (
            user_id INT UNSIGNED NOT NULL,
            day     DATE NOT NULL,
            count   INT UNSIGNED NOT NULL DEFAULT 0,
            PRIMARY KEY (user_id, day)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
    ");
    $stmt = $db->prepare("INSERT INTO ai_usage (user_id, day, count) VALUES (?, CURDATE(), 1)
                          ON DUPLICATE KEY UPDATE count = count + 1");
    $stmt->bind_param('i', $uid);
    $stmt->execute();
    $stmt = $db->prepare("SELECT count FROM ai_usage WHERE user_id = ? AND day = CURDATE()");
    $stmt->bind_param('i', $uid);
    $stmt->execute();
    return (int)($stmt->get_result()->fetch_assoc()['count'] ?? 0);
}

function aiCallLLM(array $body): array {
    $base = defined('OPENROUTER_BASE_URL') ? rtrim(OPENROUTER_BASE_URL, '/') : 'https://openrouter.ai/api/v1';
    $ch = curl_init($base . '/chat/completions');
    curl_setopt_array($ch, [
        CURLOPT_POST           => true,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT        => 120,
        CURLOPT_HTTPHEADER     => [
            'Content-Type: application/json',
            'Authorization: Bearer ' . OPENROUTER_API_KEY,
            'HTTP-Referer: https://display.intelector.com',
            'X-Title: Bruno TV',
        ],
        CURLOPT_POSTFIELDS     => json_encode($body, JSON_UNESCAPED_UNICODE),
    ]);
    $raw    = curl_exec($ch);
    $status = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $err    = curl_error($ch);
    curl_close($ch);

    if ($raw === false) return ['error' => 'No se pudo conectar con la IA: ' . $err];
    // Se decodifica como objetos para reenviar el mensaje tal cual ({} sigue siendo {})
    $json = json_decode($raw);
    $choice = $json->choices[0] ?? null;
    if ($status !== 200 || !$choice || isset($json->error)) {
        error_log("Bruno TV ai_chat: OpenRouter $status: " . substr((string)$raw, 0, 1000));
        $msg = $json->error->message ?? ('HTTP ' . $status);
        $code = $json->error->code ?? $status;
        if ($code == 401) $msg = 'La clave de OpenRouter no es válida (revisa config.php).';
        if ($code == 402) $msg = 'La cuenta de OpenRouter se quedó sin saldo.';
        if ($code == 429 || $code == 502 || $code == 503) $msg = 'La IA está saturada en este momento. Prueba de nuevo en un minuto.';
        return ['error' => $msg];
    }
    return ['choice' => $choice];
}

function aiCleanVideo($v, array $known): ?array {
    $id = is_object($v) ? (string)($v->id ?? '') : '';
    if (!preg_match('/^[A-Za-z0-9_-]{11}$/', $id)) return null;
    $base = $known[$id] ?? [];
    return [
        'id'        => $id,
        'title'     => mb_substr($base['title']   ?? (string)($v->title ?? ''), 0, 300),
        'channel'   => mb_substr($base['channel'] ?? (string)($v->channel ?? ''), 0, 200),
        'duration'  => $base['duration'] ?? '',
        'thumbnail' => "https://img.youtube.com/vi/$id/hqdefault.jpg",
    ];
}

function aiUserPlaylists(mysqli $db, int $uid): array {
    $stmt = $db->prepare("SELECT p.name, COUNT(v.id) AS n FROM playlists p
                          LEFT JOIN playlist_videos v ON v.playlist_id = p.id
                          WHERE p.user_id = ? GROUP BY p.id ORDER BY p.created_at, p.id");
    $stmt->bind_param('i', $uid);
    $stmt->execute();
    $res = $stmt->get_result();
    $out = [];
    while ($r = $res->fetch_assoc()) $out[] = ['name' => $r['name'], 'videos' => (int)$r['n']];
    return $out;
}

function aiAddToPlaylist(mysqli $db, int $uid, string $name, array $videos): array {
    $pid = playlistIdFor($db, $uid, $name, true);
    if (!$pid) return ['added' => 0, 'skipped' => count($videos)];
    $added = 0; $skipped = 0;
    $check = $db->prepare("SELECT id FROM playlist_videos WHERE playlist_id = ? AND video_id = ?");
    $posQ  = $db->prepare("SELECT COALESCE(MAX(position)+1,0) AS pos FROM playlist_videos WHERE playlist_id = ?");
    $ins   = $db->prepare("INSERT INTO playlist_videos (playlist_id, video_id, title, channel, thumbnail, position) VALUES (?,?,?,?,?,?)");
    foreach ($videos as $v) {
        $check->bind_param('is', $pid, $v['id']);
        $check->execute();
        if ($check->get_result()->num_rows > 0) { $skipped++; continue; }
        $posQ->bind_param('i', $pid);
        $posQ->execute();
        $pos = (int)$posQ->get_result()->fetch_assoc()['pos'];
        $ins->bind_param('issssi', $pid, $v['id'], $v['title'], $v['channel'], $v['thumbnail'], $pos);
        $ins->execute();
        $added++;
    }
    return ['added' => $added, 'skipped' => $skipped];
}

function aiChat(mysqli $db, int $uid, $history): array {
    if (!aiEnabled()) {
        return ['success' => false, 'error' => 'El asistente no está configurado: falta OPENROUTER_API_KEY en config.php.'];
    }
    $limit = defined('AI_DAILY_LIMIT') ? (int)AI_DAILY_LIMIT : 100;
    if (aiCountToday($db, $uid) > $limit) {
        return ['success' => false, 'error' => "Llegaste al límite de $limit mensajes al asistente por hoy. Mañana se renueva."];
    }

    // Conversación previa: solo texto (la UI guarda los turnos como texto)
    $messages = [];
    if (!is_array($history)) $history = [];
    foreach (array_slice($history, -AI_MAX_HISTORY) as $m) {
        $role = ($m['role'] ?? '') === 'assistant' ? 'assistant' : 'user';
        $text = trim(mb_substr((string)($m['content'] ?? ''), 0, AI_MAX_MSG_LEN));
        if ($text === '') continue;
        // La API pide alternar turnos: se juntan los seguidos del mismo rol
        $last = count($messages) - 1;
        if ($last >= 0 && $messages[$last]['role'] === $role) {
            $messages[$last]['content'] .= "\n\n" . $text;
        } else {
            $messages[] = ['role' => $role, 'content' => $text];
        }
    }
    while ($messages && $messages[0]['role'] !== 'user') array_shift($messages);
    if (!$messages || end($messages)['role'] !== 'user') {
        return ['success' => false, 'error' => 'Escribe un mensaje.'];
    }

    $model  = defined('AI_MODEL') ? AI_MODEL : 'anthropic/claude-sonnet-5.5';
    $effort = defined('AI_EFFORT') ? AI_EFFORT : 'low';
    array_unshift($messages, ['role' => 'system', 'content' => aiSystemPrompt()]);
    $known  = [];   // videos vistos en búsquedas de este mensaje: id => datos
    $suggestions = [];
    $added       = [];
    $replyParts  = [];

    for ($step = 0; $step < AI_MAX_STEPS; $step++) {
        $r = aiCallLLM([
            'model'       => $model,
            'max_tokens'  => 8000,
            'tools'       => aiTools(),
            'messages'    => $messages,
            'reasoning'   => ['effort' => $effort],
        ]);
        if (isset($r['error'])) {
            if ($suggestions || $added) break; // ya hay algo que mostrar
            return ['success' => false, 'error' => $r['error']];
        }
        $msg = $r['choice']->message;

        // Se reenvía el mensaje completo (con su razonamiento) tal cual
        $messages[] = $msg;

        $toolResults = [];
        $text = trim((string)($msg->content ?? ''));
        if ($text !== '') $replyParts = [$text]; // se muestra el último texto de la IA

        foreach ($msg->tool_calls ?? [] as $call) {
            $in = json_decode($call->function->arguments ?? '') ?: new stdClass();
            $block = (object)['name' => $call->function->name ?? '', 'id' => $call->id];
            $result = null; $isError = false;

            switch ($block->name) {
                case 'search_youtube':
                    $q = trim((string)($in->query ?? ''));
                    $found = $q === '' ? [] : ytSearch($q, 12);
                    if ($found === null) {
                        $result = 'No se pudo conectar a YouTube.'; $isError = true;
                    } else {
                        foreach ($found as $v) $known[$v['id']] = $v;
                        $result = json_encode(array_map(fn($v) => [
                            'id' => $v['id'], 'title' => $v['title'], 'channel' => $v['channel'],
                            'duration' => $v['duration'], 'views' => $v['views'],
                        ], $found), JSON_UNESCAPED_UNICODE);
                    }
                    break;

                case 'get_my_playlists':
                    $result = json_encode(aiUserPlaylists($db, $uid), JSON_UNESCAPED_UNICODE);
                    break;

                case 'suggest_videos':
                    $vids = array_values(array_filter(array_map(fn($v) => aiCleanVideo($v, $known), (array)($in->videos ?? []))));
                    if (!$vids) { $result = 'Ningún ID de video válido.'; $isError = true; break; }
                    $suggestions[] = ['title' => mb_substr((string)($in->title ?? 'Sugerencias'), 0, 120), 'videos' => $vids];
                    $result = 'Mostrado al usuario (' . count($vids) . ' videos).';
                    break;

                case 'add_to_playlist':
                    $name = mb_substr(trim((string)($in->playlist ?? '')), 0, 120);
                    $vids = array_values(array_filter(array_map(fn($v) => aiCleanVideo($v, $known), (array)($in->videos ?? []))));
                    if ($name === '' || !$vids) { $result = 'Falta el nombre de la lista o videos válidos.'; $isError = true; break; }
                    $res = aiAddToPlaylist($db, $uid, $name, $vids);
                    $added[] = ['playlist' => $name, 'added' => $res['added']];
                    $result = "Lista \"$name\": {$res['added']} videos añadidos" . ($res['skipped'] ? ", {$res['skipped']} ya estaban." : '.');
                    break;

                default:
                    $result = 'Herramienta desconocida.'; $isError = true;
            }

            $toolResults[] = [
                'role' => 'tool',
                'tool_call_id' => $block->id,
                'content' => $isError ? "Error: $result" : $result,
            ];
        }

        if (!$toolResults) break; // respuesta final
        foreach ($toolResults as $tr) $messages[] = $tr;
    }

    $reply = implode("\n\n", $replyParts);
    if ($reply === '' && !$suggestions && !$added) {
        $reply = 'No pude completar la búsqueda. ¿Lo intentamos con otras palabras?';
    }
    return [
        'success'     => true,
        'reply'       => $reply,
        'suggestions' => $suggestions,
        'added'       => $added,
    ];
}
