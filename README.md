# Bruno TV Control

![Bruno TV Control](docs/control.jpg)

**Bruno TV Control** es una aplicacion web para buscar videos de YouTube, organizar listas y controlar una pantalla remota de reproduccion desde un panel principal.

[![Demo Control](https://img.shields.io/badge/Demo-Control-ff0033?style=for-the-badge)](https://intelector.com/bruno/)
[![Demo Visor](https://img.shields.io/badge/Demo-Visor-111111?style=for-the-badge)](https://intelector.com/bruno/player.html)
[![Estado](https://img.shields.io/badge/Estado-En%20desarrollo-2ea44f?style=for-the-badge)](#)

## Vista general

El proyecto separa la experiencia en dos pantallas:

- **Control**: interfaz para buscar videos, crear listas, manejar la cola y controlar reproduccion, volumen y progreso.
- **Visor**: pantalla remota fullscreen pensada para TV, navegador secundario o dispositivo dedicado.

![Visor remoto](docs/player.jpg)

## Funciones

- Busqueda de videos de YouTube o carga directa por enlace.
- Listas predefinidas y listas personalizadas.
- Cola de reproduccion con acciones rapidas.
- Controles remotos de play, pausa, anterior, siguiente, volumen y progreso.
- Modo visor fullscreen para pantalla externa.
- Manifiestos PWA para instalar el control o el visor como app.
- **Cuentas de usuario**: registro e inicio de sesion; cada usuario tiene sus propias listas.
- **Asistente IA**: columna de chat que busca videos en YouTube y arma listas en tu cuenta (botón *Asistente IA*, o pestaña *IA* en el móvil). Usa OpenRouter; pon `OPENROUTER_API_KEY` en `config.php`.
- **Varios players por usuario**: cada pantalla (TV Sala, Cuarto...) tiene su propio enlace de visor y se elige desde el panel cual controlar.

## Demos

- Panel de control: <https://intelector.com/bruno/>
- Visor remoto: <https://intelector.com/bruno/player.html>

> Nota: la ruta publica funcional del visor es `player.html`.

## Estructura

```text
.
|-- index.html              # Panel de control principal
|-- index2.html             # Panel de control (vista movil / PWA)
|-- login.html              # Registro e inicio de sesion
|-- account.js              # Sesion del usuario y selector de players en el panel
|-- ai-assistant.js         # Columna del asistente IA (chat)
|-- ai.php                  # Backend del asistente IA (OpenRouter + busqueda YouTube)
|-- config.sample.php       # Plantilla de credenciales MySQL (copiar a config.php)
|-- player.html             # Visor remoto fullscreen
|-- player_web.html         # Variante web del visor
|-- api.php                 # Endpoint auxiliar
|-- styles.css              # Estilos del proyecto
|-- manifest.json           # Manifest PWA del visor
|-- manifest_control.json   # Manifest PWA del control
`-- docs/                   # Imagenes usadas en el README
```

## Instalacion

1. Copia `config.sample.php` como `config.php` y pon los datos de tu base MySQL. `config.php` no se sube a git.
2. Sube los archivos al hosting. `api.php` crea y migra las tablas solo la primera vez que se usa.
3. Abre `login.html` (o `index.html`, que redirige) y crea tu cuenta. La **primera cuenta** que se registre se queda con las listas que ya existian antes de los usuarios.

## Cuentas y players

- Cada usuario solo ve y edita sus listas. Dos usuarios pueden tener listas con el mismo nombre.
- Al registrarse se crea un player llamado "Mi TV". Desde la parte superior del panel puedes crear mas, renombrarlos o eliminarlos.
- Para vincular una pantalla usa **Copiar enlace del visor** y abre ese enlace (`player.html?k=...`) en la TV. La TV no necesita iniciar sesion; el enlace queda guardado para la app instalada.
- **Nuevo enlace** invalida el enlace anterior, por si lo compartiste con alguien.

## Uso local

Abre `index.html` en el navegador para usar el panel de control.

Para la pantalla remota, abre `player.html` en el dispositivo o ventana donde quieras reproducir los videos.

