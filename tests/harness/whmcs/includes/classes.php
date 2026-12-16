<?php

/**
 * TEST HARNESS, NOT WHMCS: the WHMCS classes the module touches.
 */

namespace WHMCS\Database {
    /** In WHMCS, WHMCS\Database\Capsule is Laravel's Capsule Manager bound to the WHMCS database. */
    class Capsule extends \Illuminate\Database\Capsule\Manager
    {
    }
}

namespace WHMCS\Config {
    use WHMCS\Database\Capsule;

    /** WHMCS\Config\Setting::getValue() reads tblconfiguration. */
    class Setting
    {
        /**
         * @return string|null
         */
        public static function getValue($setting)
        {
            $row = Capsule::table('tblconfiguration')->where('setting', $setting)->first();

            return $row === null ? null : (string) $row->value;
        }

        public static function setValue($setting, $value)
        {
            Capsule::table('tblconfiguration')->updateOrInsert(['setting' => $setting], ['value' => (string) $value]);
        }
    }
}

namespace WHMCS\Exception\Module {

    /** WHMCS throws this from <module>_config_validate to refuse the settings with a message. */
    class InvalidConfiguration extends \Exception
    {
    }
}

namespace {
    /** WHMCS's App::load_function('gateway') loads includes/gatewayfunctions.php, and so on. */
    class App
    {
        public static function load_function($name)
        {
            $file = ROOTDIR . '/includes/' . preg_replace('/[^a-z]/', '', strtolower($name)) . 'functions.php';
            if (!is_file($file)) {
                throw new \RuntimeException('Unknown WHMCS function file ' . $name);
            }
            require_once $file;
        }
    }
}
