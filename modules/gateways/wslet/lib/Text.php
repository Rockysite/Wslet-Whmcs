<?php

namespace Wslet\Whmcs;

/** The words clients see, in the language they use in WHMCS. */
final class Text
{
    private $lines;

    public function __construct(string $language)
    {
        $folder = dirname(__DIR__) . '/lang/';
        $this->lines = include $folder . 'english.php';
        if (strtolower($language) === 'arabic') {
            $this->lines = array_merge($this->lines, include $folder . 'arabic.php');
        }
    }

    public static function forClient(array $clientDetails): self
    {
        $language = '';
        if (!empty($_SESSION['Language'])) {
            $language = (string) $_SESSION['Language'];
        } elseif (!empty($clientDetails['language'])) {
            $language = (string) $clientDetails['language'];
        } elseif (!empty($GLOBALS['CONFIG']['Language'])) {
            $language = (string) $GLOBALS['CONFIG']['Language'];
        }

        return new self($language);
    }

    public function has(string $key): bool
    {
        return isset($this->lines[$key]);
    }

    /** Ready to be placed in HTML. */
    public function html(string $key): string
    {
        return htmlspecialchars($this->lines[$key], ENT_QUOTES, 'UTF-8');
    }
}
