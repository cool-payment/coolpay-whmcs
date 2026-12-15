<?php

namespace CoolPay\Whmcs;

/**
 * Customer-facing text in Indonesian (default) or English, from lang/id.php and lang/en.php.
 */
final class Lang
{
    /** @var array<string, string> */
    private $strings;

    /** @var string */
    private $code;

    /**
     * @param array<string, string> $strings
     */
    private function __construct(string $code, array $strings)
    {
        $this->code = $code;
        $this->strings = $strings;
    }

    /** English when the client (or else the system) language is English, otherwise Indonesian. */
    public static function forParams(array $params): self
    {
        $language = '';
        if (isset($params['clientdetails']['language']) && is_string($params['clientdetails']['language'])) {
            $language = $params['clientdetails']['language'];
        }
        if ($language === '' && class_exists('WHMCS\\Config\\Setting')) {
            $language = (string) \WHMCS\Config\Setting::getValue('Language');
        }

        return self::load(strtolower(trim($language, " \t\n\r\0\x0B")) === 'english' ? 'en' : 'id');
    }

    public static function load(string $code): self
    {
        $code = $code === 'en' ? 'en' : 'id';
        $strings = require __DIR__ . '/../lang/' . $code . '.php';

        return new self($code, is_array($strings) ? $strings : []);
    }

    public function code(): string
    {
        return $this->code;
    }

    /**
     * @param array<string, string> $replace values for :name placeholders
     */
    public function get(string $key, array $replace = []): string
    {
        $text = $this->strings[$key] ?? $key;
        foreach ($replace as $name => $value) {
            $text = str_replace(':' . $name, $value, $text);
        }

        return $text;
    }
}
