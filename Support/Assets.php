<?php

namespace Burrow\Addons\Burrow\Support;

final class Assets
{
    private static bool $loaded = false;

    public static function loadCp(): void
    {
        if (self::$loaded || REQ !== 'CP') {
            return;
        }

        ee()->cp->load_package_css('burrow');
        ee()->cp->load_package_js('burrow');
        ee()->javascript->set_global('BurrowCp', [
            'version' => BURROW_VERSION,
            'baseUrl' => ee('CP/URL')->make('addons/settings/burrow')->compile(),
        ]);
        ee()->javascript->output('window.BurrowCpApp && BurrowCpApp.boot && BurrowCpApp.boot();');

        self::$loaded = true;
    }
}
