<?php

namespace FacuM\EfficientQueues\Ipc;

use FacuM\EfficientQueues\Support\Clock;

class IpcChannel
{
    private $stream;
    private $buffer = '';
    private $maximumBytes;
    private $clock;

    public function __construct($stream, $maximumBytes = 16384, $blocking = false)
    {
        if (!is_resource($stream)) {
            throw new IpcException('An IPC channel requires a stream resource.');
        }

        $this->stream = $stream;
        $this->maximumBytes = max(1024, (int) $maximumBytes);
        $this->clock = new Clock();
        stream_set_blocking($this->stream, $blocking ? 1 : 0);
    }

    public static function pair()
    {
        if (!function_exists('stream_socket_pair')) {
            throw new IpcException('stream_socket_pair is required.');
        }

        $pair = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, 0);
        if ($pair === false) {
            throw new IpcException('Unable to create an IPC socket pair.');
        }

        return $pair;
    }

    public function send($type, array $payload = array())
    {
        if (!$this->isOpen()) {
            return false;
        }

        $event = array(
            'type' => (string) $type,
            'timestamp' => $this->clock->iso8601(),
            'pid' => getmypid(),
            'payload' => $payload,
        );
        $encoded = json_encode($event, JSON_UNESCAPED_SLASHES);

        if ($encoded === false) {
            $encoded = json_encode(array(
                'type' => 'encoding_error',
                'timestamp' => $this->clock->iso8601(),
                'pid' => getmypid(),
                'payload' => array('original_type' => (string) $type),
            ));
        }

        if (strlen($encoded) > $this->maximumBytes) {
            $encoded = json_encode(array(
                'type' => 'event_truncated',
                'timestamp' => $this->clock->iso8601(),
                'pid' => getmypid(),
                'payload' => array(
                    'original_type' => (string) $type,
                    'original_bytes' => strlen($encoded),
                ),
            ));
        }

        return $this->write($encoded . "\n");
    }

    private function write($message)
    {
        $length = strlen($message);
        $offset = 0;
        $attempts = 0;

        while ($offset < $length && $attempts < 8) {
            $written = @fwrite($this->stream, substr($message, $offset));
            if ($written === false) {
                return false;
            }
            if ($written === 0) {
                $attempts++;
                usleep(1000);
                continue;
            }
            $offset += $written;
        }

        return $offset === $length;
    }

    public function receive()
    {
        if (!$this->isOpen()) {
            return array();
        }

        while (true) {
            $chunk = @fread($this->stream, 8192);
            if ($chunk === false || $chunk === '') {
                break;
            }
            $this->buffer .= $chunk;
            if (strlen($chunk) < 8192) {
                break;
            }
        }

        $events = array();
        while (($position = strpos($this->buffer, "\n")) !== false) {
            $line = substr($this->buffer, 0, $position);
            $this->buffer = substr($this->buffer, $position + 1);
            if ($line === '') {
                continue;
            }
            $decoded = json_decode($line, true);
            if (is_array($decoded) && isset($decoded['type'])) {
                $events[] = $decoded;
            } else {
                $events[] = array(
                    'type' => 'protocol_error',
                    'timestamp' => $this->clock->iso8601(),
                    'pid' => getmypid(),
                    'payload' => array('line_bytes' => strlen($line)),
                );
            }
        }

        return $events;
    }

    public function stream()
    {
        return $this->stream;
    }

    public function isEof()
    {
        return !$this->isOpen() || feof($this->stream);
    }

    public function isOpen()
    {
        return is_resource($this->stream);
    }

    public function close()
    {
        if ($this->isOpen()) {
            fclose($this->stream);
        }
        $this->stream = null;
    }
}
