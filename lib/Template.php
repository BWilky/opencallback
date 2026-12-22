<?php
namespace FreePBX\modules\Opencallback;

class Template
{
    /** Fill {name} fields in a message. A field with no value becomes nothing. */
    public static function render($template, array $values)
    {
        return preg_replace_callback('/\{([a-z_]+)\}/', function ($m) use ($values) {
            return isset($values[$m[1]]) ? (string) $values[$m[1]] : '';
        }, (string) $template);
    }
}
