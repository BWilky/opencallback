<?php
namespace FreePBX\modules\Opencallback;

/**
 * A small client for the Asterisk Manager Interface: sign in, send actions, read events.
 */
class Ami
{
    private $host;
    private $port;
    private $user;
    private $secret;
    private $socket;
    private $buffer = '';
    private $seq = 0;
    public $error = '';

    public function __construct($host, $port, $user, $secret)
    {
        $this->host = $host;
        $this->port = (int) $port;
        $this->user = $user;
        $this->secret = $secret;
    }

    public function connected()
    {
        return is_resource($this->socket) && !feof($this->socket);
    }

    /**
     * Connect and sign in.
     *
     * @param string[] $events only events whose text matches one of these are sent to us
     */
    public function connect(array $events = [])
    {
        $this->close();
        $this->error = '';
        $socket = @fsockopen($this->host, $this->port, $errno, $errstr, 5);
        if (!$socket) {
            $this->error = 'cannot connect to ' . $this->host . ':' . $this->port . ': ' . $errstr;
            return false;
        }
        stream_set_timeout($socket, 5);
        fgets($socket);
        // From here on reads must not wait for a full buffer.
        stream_set_blocking($socket, false);
        $this->socket = $socket;
        $this->buffer = '';
        $reply = $this->request(['Action' => 'Login', 'Username' => $this->user, 'Secret' => $this->secret, 'Events' => 'on']);
        if (!$reply || ($reply['Response'] ?? '') !== 'Success') {
            $this->error = 'sign-in refused: ' . ($reply['Message'] ?? 'no answer');
            $this->close();
            return false;
        }
        foreach ($events as $filter) {
            $this->request(['Action' => 'Filter', 'Operation' => 'Add', 'Filter' => $filter]);
        }
        return true;
    }

    public function close()
    {
        if (is_resource($this->socket)) {
            @fclose($this->socket);
        }
        $this->socket = null;
    }

    /** Send an action. Returns the ActionID it went out with. */
    public function send(array $action)
    {
        if (!isset($action['ActionID'])) {
            $action['ActionID'] = 'ocb' . getmypid() . '-' . (++$this->seq);
        }
        $out = '';
        foreach ($action as $key => $value) {
            foreach ((array) $value as $v) {
                $out .= $key . ': ' . str_replace(["\r", "\n"], ' ', (string) $v) . "\r\n";
            }
        }
        if (!$this->connected() || @fwrite($this->socket, $out . "\r\n") === false) {
            $this->close();
            return null;
        }
        return $action['ActionID'];
    }

    /** Send an action and wait for its answer (used while signing in, when nothing else is going on). */
    private function request(array $action)
    {
        $id = $this->send($action);
        $until = microtime(true) + 5;
        while ($id && microtime(true) < $until) {
            foreach ($this->read(0.5) as $m) {
                if (($m['ActionID'] ?? '') === $id && isset($m['Response'])) {
                    return $m;
                }
            }
        }
        return null;
    }

    /**
     * Read what has arrived, waiting up to $wait seconds for something.
     *
     * @return array[] messages, each an array of the fields Asterisk sent
     */
    public function read($wait = 0.5)
    {
        if (!$this->connected()) {
            return [];
        }
        $r = [$this->socket];
        $w = null;
        $e = null;
        $sec = (int) floor($wait);
        if (@stream_select($r, $w, $e, $sec, (int) (($wait - $sec) * 1000000)) > 0) {
            while (($chunk = @fread($this->socket, 65536)) !== false && $chunk !== '') {
                $this->buffer .= $chunk;
            }
            if (feof($this->socket)) {
                $this->close();
            }
        }
        $messages = [];
        while (($end = strpos($this->buffer, "\r\n\r\n")) !== false) {
            $block = substr($this->buffer, 0, $end);
            $this->buffer = substr($this->buffer, $end + 4);
            $m = self::parse($block);
            if ($m) {
                $messages[] = $m;
            }
        }
        return $messages;
    }

    /**
     * One message as its fields. A field given twice keeps its first value: Asterisk writes its
     * own fields first, and a user event carries whatever fields its sender added after them, so
     * a sender must not be able to pass one off as another event or as the answer to an action.
     */
    public static function parse($block)
    {
        $m = [];
        foreach (explode("\r\n", (string) $block) as $line) {
            $colon = strpos($line, ':');
            if ($colon !== false && !array_key_exists(substr($line, 0, $colon), $m)) {
                $m[substr($line, 0, $colon)] = ltrim(substr($line, $colon + 1));
            }
        }
        return $m;
    }
}
