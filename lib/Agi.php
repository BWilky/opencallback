<?php
namespace FreePBX\modules\Opencallback;

/**
 * The little of the Asterisk Gateway Interface the module's script needs.
 */
class Agi
{
    /** What Asterisk told us about the call: uniqueid, callerid, calleridname, arg_1 ... */
    public $env = [];
    private $in;
    private $out;

    public function __construct($in = null, $out = null)
    {
        $this->in = $in ?: STDIN;
        $this->out = $out ?: STDOUT;
        while (($line = fgets($this->in)) !== false) {
            $line = trim($line);
            if ($line === '') {
                break;
            }
            if (preg_match('/^agi_(\w+):\s*(.*)$/', $line, $m)) {
                $this->env[$m[1]] = $m[2];
            }
        }
    }

    public function arg($n, $default = '')
    {
        return $this->env['arg_' . $n] ?? $default;
    }

    private function command($text)
    {
        fwrite($this->out, $text . "\n");
        fflush($this->out);
        return trim((string) fgets($this->in));
    }

    public function set($name, $value)
    {
        $this->command('SET VARIABLE ' . $name . ' "' . str_replace(['\\', '"', "\n", "\r"], ['\\\\', '\\"', ' ', ' '], (string) $value) . '"');
    }

    public function get($name)
    {
        $reply = $this->command('GET VARIABLE ' . $name);
        return preg_match('/^200 result=1 \((.*)\)$/', $reply, $m) ? $m[1] : '';
    }

    public function verbose($message)
    {
        $this->command('VERBOSE "' . str_replace(['\\', '"', "\n"], ['\\\\', "'", ' '], (string) $message) . '" 3');
    }
}
