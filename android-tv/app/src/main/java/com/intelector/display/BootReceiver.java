package com.intelector.display;

import android.content.BroadcastReceiver;
import android.content.Context;
import android.content.Intent;

/** Abre el player al encender la TV. */
public class BootReceiver extends BroadcastReceiver {
    @Override
    public void onReceive(Context context, Intent intent) {
        String a = intent.getAction();
        if (a == null || !(a.equals(Intent.ACTION_BOOT_COMPLETED) || a.endsWith("QUICKBOOT_POWERON"))) return;
        Intent start = new Intent(context, MainActivity.class);
        start.addFlags(Intent.FLAG_ACTIVITY_NEW_TASK | Intent.FLAG_ACTIVITY_CLEAR_TOP);
        try {
            context.startActivity(start);
        } catch (Exception ignored) { }
    }
}
