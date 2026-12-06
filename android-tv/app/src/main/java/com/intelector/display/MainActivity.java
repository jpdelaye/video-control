package com.intelector.display;

import android.annotation.SuppressLint;
import android.app.Activity;
import android.app.AlertDialog;
import android.content.Intent;
import android.content.SharedPreferences;
import android.graphics.Color;
import android.net.Uri;
import android.os.Build;
import android.os.Bundle;
import android.os.Handler;
import android.os.Looper;
import android.provider.Settings;
import android.view.KeyEvent;
import android.view.View;
import android.view.WindowManager;
import android.webkit.RenderProcessGoneDetail;
import android.webkit.WebChromeClient;
import android.webkit.WebResourceError;
import android.webkit.WebResourceRequest;
import android.webkit.WebSettings;
import android.webkit.WebView;
import android.webkit.WebViewClient;
import android.widget.FrameLayout;
import android.widget.Toast;

/**
 * Player de Bruno TV para Android TV / Google TV / Fire TV.
 * Abre a pantalla completa la web del player (tv.html → player.html?k=CLAVE).
 * La vinculación con código y la clave guardada viven en la web (localStorage del WebView).
 */
public class MainActivity extends Activity {

    private static final long RETRY_MS = 10_000;

    private WebView webView;
    private FrameLayout root;
    private final Handler handler = new Handler(Looper.getMainLooper());
    private long lastBackPress = 0;
    private boolean showingError = false;
    private String lastGoodUrl = BuildConfig.PLAYER_URL;

    private final Runnable retry = new Runnable() {
        @Override public void run() {
            if (webView != null) {
                showingError = false;
                webView.loadUrl(lastGoodUrl);
            }
        }
    };

    @Override
    protected void onCreate(Bundle savedInstanceState) {
        super.onCreate(savedInstanceState);
        getWindow().addFlags(WindowManager.LayoutParams.FLAG_KEEP_SCREEN_ON
                | WindowManager.LayoutParams.FLAG_FULLSCREEN);

        root = new FrameLayout(this);
        root.setBackgroundColor(Color.BLACK);
        root.setKeepScreenOn(true);
        setContentView(root);

        createWebView();
        webView.loadUrl(BuildConfig.PLAYER_URL);

        askOverlayPermissionOnce();
    }

    @SuppressLint("SetJavaScriptEnabled")
    private void createWebView() {
        webView = new WebView(this);
        webView.setBackgroundColor(Color.BLACK);
        webView.setKeepScreenOn(true);
        webView.setFocusable(true);
        webView.setFocusableInTouchMode(true);

        WebSettings s = webView.getSettings();
        s.setJavaScriptEnabled(true);
        s.setDomStorageEnabled(true);
        s.setDatabaseEnabled(true);
        s.setMediaPlaybackRequiresUserGesture(false); // autoplay sin tocar la pantalla
        s.setLoadWithOverviewMode(true);
        s.setUseWideViewPort(true);
        s.setCacheMode(WebSettings.LOAD_DEFAULT);
        if (Build.VERSION.SDK_INT >= Build.VERSION_CODES.LOLLIPOP) {
            s.setMixedContentMode(WebSettings.MIXED_CONTENT_COMPATIBILITY_MODE);
        }
        // La web detecta la app por esta marca y se salta el "toca para empezar"
        s.setUserAgentString(s.getUserAgentString() + " BrunoTVApp/" + BuildConfig.VERSION_NAME);

        webView.setWebChromeClient(new WebChromeClient());
        webView.setWebViewClient(new WebViewClient() {
            @Override
            public void onPageFinished(WebView view, String url) {
                if (!showingError && url != null && url.startsWith("http")) lastGoodUrl = url;
            }

            @Override
            public void onReceivedError(WebView view, WebResourceRequest req, WebResourceError err) {
                if (Build.VERSION.SDK_INT >= Build.VERSION_CODES.M && req.isForMainFrame()) {
                    showOffline(err.getDescription() == null ? "" : err.getDescription().toString());
                }
            }

            @SuppressWarnings("deprecation")
            @Override
            public void onReceivedError(WebView view, int code, String desc, String failingUrl) {
                if (Build.VERSION.SDK_INT < Build.VERSION_CODES.M) showOffline(desc);
            }

            @Override
            public boolean onRenderProcessGone(WebView view, RenderProcessGoneDetail detail) {
                // El motor del navegador se cayó (poca memoria): crear otro y seguir
                root.removeView(webView);
                webView.destroy();
                createWebView();
                webView.loadUrl(lastGoodUrl);
                return true;
            }
        });

        root.addView(webView, new FrameLayout.LayoutParams(
                FrameLayout.LayoutParams.MATCH_PARENT, FrameLayout.LayoutParams.MATCH_PARENT));
        webView.requestFocus();
    }

    private void showOffline(String detail) {
        if (showingError) return;
        showingError = true;
        String html = "<html><body style='margin:0;background:#0f0f13;color:#fff;font-family:sans-serif;"
                + "display:flex;align-items:center;justify-content:center;height:100vh;text-align:center'>"
                + "<div><h2 style='font-weight:600'>Sin conexión</h2>"
                + "<p style='color:#999'>Revisa el Wi-Fi o el cable de red de la TV.<br>"
                + "Se reintentará automáticamente en unos segundos.</p></div></body></html>";
        webView.loadDataWithBaseURL(null, html, "text/html", "utf-8", null);
        handler.removeCallbacks(retry);
        handler.postDelayed(retry, RETRY_MS);
    }

    /** Volver a la pantalla de código para vincular la TV a otro player. */
    private void relink() {
        new AlertDialog.Builder(this)
                .setTitle("Vincular a otro player")
                .setMessage("Se mostrará un código nuevo para vincular esta TV desde el panel.")
                .setPositiveButton("Vincular de nuevo", (d, w) -> webView.evaluateJavascript(
                        "try{localStorage.removeItem('bt_player_key')}catch(e){}", v -> {
                            Uri u = Uri.parse(BuildConfig.PLAYER_URL).buildUpon()
                                    .appendQueryParameter("relink", "1").build();
                            lastGoodUrl = BuildConfig.PLAYER_URL;
                            webView.loadUrl(u.toString());
                        }))
                .setNeutralButton("Recargar", (d, w) -> webView.reload())
                .setNegativeButton("Cancelar", null)
                .show();
    }

    @Override
    public boolean dispatchKeyEvent(KeyEvent event) {
        if (event.getAction() == KeyEvent.ACTION_DOWN) {
            int code = event.getKeyCode();
            if (code == KeyEvent.KEYCODE_MENU || code == KeyEvent.KEYCODE_SETTINGS
                    || code == KeyEvent.KEYCODE_INFO || code == KeyEvent.KEYCODE_GUIDE) {
                relink();
                return true;
            }
            if (code == KeyEvent.KEYCODE_BACK) {
                long now = System.currentTimeMillis();
                if (now - lastBackPress < 2500) {
                    finish();
                } else {
                    lastBackPress = now;
                    Toast.makeText(this, "Pulsa atrás otra vez para salir · Menú para vincular otro player",
                            Toast.LENGTH_LONG).show();
                }
                return true;
            }
        }
        return super.dispatchKeyEvent(event);
    }

    /**
     * En Android 10+ una app solo puede abrirse sola al encender si tiene permiso
     * "mostrar sobre otras apps". Lo pedimos una vez; si la TV no tiene esa pantalla, se ignora.
     */
    private void askOverlayPermissionOnce() {
        if (Build.VERSION.SDK_INT < Build.VERSION_CODES.Q) return;
        if (Settings.canDrawOverlays(this)) return;
        SharedPreferences p = getSharedPreferences("app", MODE_PRIVATE);
        if (p.getBoolean("asked_overlay", false)) return;
        p.edit().putBoolean("asked_overlay", true).apply();
        try {
            startActivity(new Intent(Settings.ACTION_MANAGE_OVERLAY_PERMISSION,
                    Uri.parse("package:" + getPackageName())));
            Toast.makeText(this, "Activa el permiso para que Bruno TV se abra sola al encender la TV",
                    Toast.LENGTH_LONG).show();
        } catch (Exception ignored) { }
    }

    private void hideSystemUi() {
        getWindow().getDecorView().setSystemUiVisibility(
                View.SYSTEM_UI_FLAG_IMMERSIVE_STICKY
                        | View.SYSTEM_UI_FLAG_FULLSCREEN
                        | View.SYSTEM_UI_FLAG_HIDE_NAVIGATION
                        | View.SYSTEM_UI_FLAG_LAYOUT_STABLE
                        | View.SYSTEM_UI_FLAG_LAYOUT_HIDE_NAVIGATION
                        | View.SYSTEM_UI_FLAG_LAYOUT_FULLSCREEN);
    }

    @Override
    public void onWindowFocusChanged(boolean hasFocus) {
        super.onWindowFocusChanged(hasFocus);
        if (hasFocus) hideSystemUi();
    }

    @Override
    protected void onResume() {
        super.onResume();
        hideSystemUi();
        if (webView != null) webView.onResume();
    }

    @Override
    protected void onPause() {
        // Al salir de la app (botón Home) que no siga sonando de fondo
        if (webView != null) webView.onPause();
        super.onPause();
    }

    @Override
    protected void onDestroy() {
        handler.removeCallbacksAndMessages(null);
        if (webView != null) webView.destroy();
        super.onDestroy();
    }
}
