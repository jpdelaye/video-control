<?php
// Copia este archivo como config.php (no se sube a git) y pon tus datos de MySQL.
define('DB_HOST', 'localhost');
define('DB_USER', 'tu_usuario');
define('DB_PASS', 'tu_contraseña');
define('DB_NAME', 'tu_base_de_datos');

// Asistente IA (opcional), vía OpenRouter: clave de https://openrouter.ai/keys
// (también puede ir sola en ai-config.php, que no se sube a git)
// Sin esta línea la columna del asistente avisa que no está configurado.
// define('OPENROUTER_API_KEY', 'sk-or-v1-...');
// define('AI_MODEL', 'anthropic/claude-sonnet-5.5');  // cualquier modelo de OpenRouter con herramientas
// define('AI_EFFORT', 'low');                         // razonamiento: low | medium | high
// define('AI_DAILY_LIMIT', 100);                      // mensajes por usuario y día
