<?php
/**
 * pukoframework.
 * MVC PHP Framework for quick and fast PHP Application Development.
 * Copyright (c) 2016, Didit Velliz
 *
 * @author Didit Velliz
 * @link https://github.com/velliz/pukoframework
 * @since Version 1.1.7
 */

namespace pukoframework\middleware;

use ErrorException;
use Exception;
use SplObjectStorage;
use Throwable;
use pukoframework\Framework;
use pukoframework\log\LogLevel;
use pukoframework\peh\ThrowConsole;
use Ratchet\ConnectionInterface;
use Ratchet\Http\HttpServer;
use Ratchet\Http\OriginCheck;
use Ratchet\MessageComponentInterface;
use Ratchet\Server\IoServer;
use Ratchet\WebSocket\WsServer;
use React\EventLoop\Loop;
use React\EventLoop\LoopInterface;
use React\EventLoop\TimerInterface;
use React\Socket\SocketServer;

/**
 * Class Sockets
 * @package pukoframework\middleware
 *
 * WebSocket server controller. The controller function runs first, then the server starts:
 *
 * class chat extends Sockets
 * {
 *     public function main()
 *     {
 *         $this->SOCKET_PORT = 8090;
 *
 *         $this->On('join', function ($conn, $data) {
 *             $this->Join($conn, $data['room']);
 *             $this->ToRoom($data['room'], 'joined', ['id' => $this->Id($conn)], $conn);
 *         });
 *         $this->On('say', function ($conn, $data) {
 *             $this->ToRoom($data['room'], 'said', ['from' => $this->Id($conn), 'text' => $data['text']]);
 *         });
 *         $this->On('time', function () {
 *             return ['now' => date('c')];   //a returned value is the reply to the sender
 *         });
 *     }
 * }
 *
 * Messages are JSON: {"event": "say", "data": {...}, "id": "optional request id"}
 * Replies and pushes: {"event": "said", "data": {...}} (with "id" when replying to a request)
 * Errors:             {"event": "error", "data": {"message": "...", "code": 0, "error_id": "..."}, "id": ...}
 * Built in:           {"event": "ping"} is answered with {"event": "pong"}
 *
 * Subclasses that implement onOpen/onMessage/onClose/onError themselves keep working:
 * they replace this routing with their own.
 */
abstract class Sockets extends Controller implements MessageComponentInterface
{

    /**
     * @var int port to listen on
     */
    var $SOCKET_PORT = 8090;

    /**
     * @var string address to listen on, 127.0.0.1 for local only
     */
    var $SOCKET_HOST = '0.0.0.0';

    /**
     * @var int seconds between websocket pings; idle clients that miss one are closed. 0 = off
     */
    var $KEEP_ALIVE = 30;

    /**
     * @var array allowed browser origins, e.g. ['example.com']. Empty = any origin
     */
    var $ALLOWED_ORIGINS = [];

    /**
     * @var int largest accepted message in bytes, larger ones close the connection (1009). 0 = no limit
     */
    var $MAX_MESSAGE_SIZE = 65536;

    /**
     * @var bool print connections and errors on the console
     */
    var $VERBOSE = true;

    /**
     * @var SplObjectStorage connection => ['id', 'query', 'headers', 'user', 'rooms', 'data']
     */
    protected $clients;

    /**
     * @var callable[] event name => handler
     */
    private $events = [];

    /**
     * @var array room => [connection id => connection]
     */
    private $rooms = [];

    /**
     * @var LoopInterface|null
     */
    protected $loop;

    /**
     * Sockets constructor.
     */
    public function __construct()
    {
        $exception_handler = new ThrowConsole('Sockets Error');
        $exception_handler->setLogger($this);

        set_exception_handler(array($exception_handler, 'ExceptionHandler'));
        set_error_handler(array($exception_handler, 'ErrorHandler'));

        $this->clients = new SplObjectStorage();

        //react runs its global loop by itself when the script ends; with timers from Every()
        //and an error before Serve() that would leave a process running without a server.
        //Serve() runs the loop explicitly, so turn that automatic run off.
        Loop::stop();
    }

    public function BeforeInitialize()
    {
        return array();
    }

    public function AfterInitialize()
    {
        return array();
    }

    #region hooks for subclasses

    /**
     * Decide whether a client may connect. Return false to refuse it (closed with 1008),
     * true to accept it, or an array (the user) to accept it and keep that user with the connection.
     *
     * $query is the url query (?token=...), $headers the handshake headers with lower case names.
     *
     * @param ConnectionInterface $conn
     * @param array $query
     * @param array $headers
     * @return bool|array
     */
    protected function Authenticate(ConnectionInterface $conn, array $query, array $headers)
    {
        return true;
    }

    /**
     * @param ConnectionInterface $conn
     */
    protected function OnConnect(ConnectionInterface $conn)
    {
    }

    /**
     * @param ConnectionInterface $conn
     */
    protected function OnDisconnect(ConnectionInterface $conn)
    {
    }

    /**
     * A message that is not JSON with an "event". Default: answer with an error.
     *
     * @param ConnectionInterface $conn
     * @param string $message
     */
    protected function OnRaw(ConnectionInterface $conn, $message)
    {
        $this->SendError($conn, 'Message must be JSON like {"event": "name", "data": {}}.');
    }

    /**
     * Called when a handler throws. The client gets an error event and stays connected.
     *
     * @param ConnectionInterface|null $conn
     * @param Throwable $error
     */
    protected function OnFailure($conn, Throwable $error)
    {
    }

    #endregion

    #region api

    /**
     * Handle an event sent by clients. The handler receives ($connection, $data, $message);
     * a returned value other than null is sent back to the sender as the reply.
     *
     * @param string $event
     * @param callable $handler
     * @return $this
     */
    public function On($event, callable $handler)
    {
        $this->events[(string)$event] = $handler;
        return $this;
    }

    /**
     * Run a callback every $seconds while the server runs, e.g. to push updates.
     *
     * @param float $seconds
     * @param callable $callback
     * @return TimerInterface
     */
    public function Every($seconds, callable $callback)
    {
        return Loop::get()->addPeriodicTimer($seconds, function () use ($callback) {
            $this->Guard(null, $callback);
        });
    }

    /**
     * Run a callback once after $seconds.
     *
     * @param float $seconds
     * @param callable $callback
     * @return TimerInterface
     */
    public function After($seconds, callable $callback)
    {
        return Loop::get()->addTimer($seconds, function () use ($callback) {
            $this->Guard(null, $callback);
        });
    }

    /**
     * @param ConnectionInterface $conn
     * @param string $event
     * @param mixed $data
     * @param string|int|null $id request id this message answers
     */
    public function Send(ConnectionInterface $conn, $event, $data = null, $id = null)
    {
        $conn->send($this->Encode($event, $data, $id));
    }

    /**
     * @param string|int $connectionId
     * @param string $event
     * @param mixed $data
     * @return bool false when no such client is connected
     */
    public function SendTo($connectionId, $event, $data = null)
    {
        $conn = $this->Find($connectionId);
        if ($conn === null) {
            return false;
        }
        $this->Send($conn, $event, $data);
        return true;
    }

    /**
     * Send to every connected client.
     *
     * @param string $event
     * @param mixed $data
     * @param ConnectionInterface|null $except usually the sender
     */
    public function Broadcast($event, $data = null, ?ConnectionInterface $except = null)
    {
        $payload = $this->Encode($event, $data);
        foreach ($this->clients as $conn) {
            if ($conn !== $except) {
                $conn->send($payload);
            }
        }
    }

    /**
     * @param ConnectionInterface $conn
     * @param string $room
     */
    public function Join(ConnectionInterface $conn, $room)
    {
        $room = (string)$room;
        if (!$this->clients->contains($conn)) {
            return;
        }
        $this->rooms[$room][$this->Id($conn)] = $conn;

        $info = $this->clients[$conn];
        $info['rooms'][$room] = true;
        $this->clients[$conn] = $info;
    }

    /**
     * @param ConnectionInterface $conn
     * @param string $room
     */
    public function Leave(ConnectionInterface $conn, $room)
    {
        $room = (string)$room;
        unset($this->rooms[$room][$this->Id($conn)]);
        if (empty($this->rooms[$room])) {
            unset($this->rooms[$room]);
        }
        if ($this->clients->contains($conn)) {
            $info = $this->clients[$conn];
            unset($info['rooms'][$room]);
            $this->clients[$conn] = $info;
        }
    }

    /**
     * Send to every client in a room.
     *
     * @param string $room
     * @param string $event
     * @param mixed $data
     * @param ConnectionInterface|null $except
     */
    public function ToRoom($room, $event, $data = null, ?ConnectionInterface $except = null)
    {
        $payload = $this->Encode($event, $data);
        foreach ($this->rooms[(string)$room] ?? [] as $conn) {
            if ($conn !== $except) {
                $conn->send($payload);
            }
        }
    }

    /**
     * @param ConnectionInterface $conn
     * @return array room names
     */
    public function RoomsOf(ConnectionInterface $conn)
    {
        if (!$this->clients->contains($conn)) {
            return [];
        }
        return array_keys($this->clients[$conn]['rooms']);
    }

    /**
     * @param string $room
     * @return int
     */
    public function RoomSize($room)
    {
        return count($this->rooms[(string)$room] ?? []);
    }

    /**
     * @return int connected clients
     */
    public function Count()
    {
        return count($this->clients);
    }

    /**
     * @param ConnectionInterface $conn
     * @return string|int connection id, unique while the server runs
     */
    public function Id(ConnectionInterface $conn)
    {
        return $conn->resourceId ?? spl_object_id($conn);
    }

    /**
     * @param string|int $connectionId
     * @return ConnectionInterface|null
     */
    public function Find($connectionId)
    {
        foreach ($this->clients as $conn) {
            if ((string)$this->Id($conn) === (string)$connectionId) {
                return $conn;
            }
        }
        return null;
    }

    /**
     * The value returned by Authenticate when it was an array.
     *
     * @param ConnectionInterface $conn
     * @return array|null
     */
    public function User(ConnectionInterface $conn)
    {
        return $this->clients->contains($conn) ? $this->clients[$conn]['user'] : null;
    }

    /**
     * @param ConnectionInterface $conn
     * @return array query of the connection url
     */
    public function Query(ConnectionInterface $conn)
    {
        return $this->clients->contains($conn) ? $this->clients[$conn]['query'] : [];
    }

    /**
     * Keep a value with the connection.
     *
     * @param ConnectionInterface $conn
     * @param string $key
     * @param mixed $value
     */
    public function SetData(ConnectionInterface $conn, $key, $value)
    {
        if (!$this->clients->contains($conn)) {
            return;
        }
        $info = $this->clients[$conn];
        $info['data'][$key] = $value;
        $this->clients[$conn] = $info;
    }

    /**
     * @param ConnectionInterface $conn
     * @param string $key
     * @param mixed $default
     * @return mixed
     */
    public function GetData(ConnectionInterface $conn, $key, $default = null)
    {
        if (!$this->clients->contains($conn)) {
            return $default;
        }
        return $this->clients[$conn]['data'][$key] ?? $default;
    }

    /**
     * @param ConnectionInterface $conn
     * @param int $code websocket close code: 1000 normal, 1008 policy, 1009 too big, 1011 server error
     */
    public function Disconnect(ConnectionInterface $conn, $code = 1000)
    {
        $conn->close($code);
    }

    /**
     * Start the server. Called by the framework after the controller function; blocks until stopped.
     */
    public function Serve()
    {
        $this->loop = Loop::get();

        $ws = new WsServer($this);
        if ($this->KEEP_ALIVE > 0) {
            $ws->enableKeepAlive($this->loop, $this->KEEP_ALIVE);
        }

        $component = $ws;
        if (count($this->ALLOWED_ORIGINS) > 0) {
            $component = new OriginCheck($ws);
            //set directly: the constructor merges with "+", which drops entries
            $component->allowedOrigins = array_values($this->ALLOWED_ORIGINS);
        }

        $socket = new SocketServer("{$this->SOCKET_HOST}:{$this->SOCKET_PORT}", [], $this->loop);
        $server = new IoServer(new HttpServer($component), $socket, $this->loop);

        //from now on a php warning in a handler fails that message only, not the whole server
        set_error_handler([$this, 'ErrorToException']);

        $this->StopOnSignals();

        $this->Output("listening on ws://{$this->SOCKET_HOST}:{$this->SOCKET_PORT}");
        $server->run();
    }

    /**
     * Close every client and stop the server.
     */
    public function Stop()
    {
        foreach ($this->clients as $conn) {
            $conn->close(1001);
        }
        if ($this->loop !== null) {
            $this->loop->stop();
        }
        $this->Output('stopped');
    }

    #endregion

    #region ratchet MessageComponentInterface

    /**
     * @param ConnectionInterface $conn
     */
    public function onOpen(ConnectionInterface $conn)
    {
        $request = $conn->httpRequest ?? null;
        $query = [];
        $headers = [];
        if ($request !== null) {
            parse_str($request->getUri()->getQuery(), $query);
            foreach ($request->getHeaders() as $name => $values) {
                $headers[strtolower($name)] = implode(', ', $values);
            }
        }

        $this->clients->attach($conn, [
            'id' => $this->Id($conn),
            'query' => $query,
            'headers' => $headers,
            'user' => null,
            'rooms' => [],
            'data' => [],
        ]);

        $accepted = $this->Guard($conn, function () use ($conn, $query, $headers) {
            $user = $this->Authenticate($conn, $query, $headers);
            if ($user === false || $user === null) {
                $this->Output("refused #{$this->Id($conn)}");
                $this->SendError($conn, 'Unauthorized.', 401);
                $this->Forget($conn);
                $conn->close(1008);
                return;
            }
            if (is_array($user)) {
                $info = $this->clients[$conn];
                $info['user'] = $user;
                $this->clients[$conn] = $info;
            }

            $this->Output("connected #{$this->Id($conn)} ({$this->Count()} online)");
            $this->OnConnect($conn);
        });
        if (!$accepted && $this->clients->contains($conn)) {
            //Authenticate or OnConnect failed: do not keep a half set up client
            $this->Forget($conn);
            $conn->close(1011);
        }
    }

    /**
     * @param ConnectionInterface $from
     * @param string $msg
     */
    public function onMessage(ConnectionInterface $from, $msg)
    {
        if (!$this->clients->contains($from)) {
            return;
        }
        $msg = (string)$msg;
        if ($this->MAX_MESSAGE_SIZE > 0 && strlen($msg) > $this->MAX_MESSAGE_SIZE) {
            $this->SendError($from, "Message is larger than {$this->MAX_MESSAGE_SIZE} bytes.", 1009);
            $from->close(1009);
            return;
        }

        $message = json_decode($msg, true);
        if (!is_array($message) || !isset($message['event']) || !is_string($message['event'])) {
            $this->Guard($from, function () use ($from, $msg) {
                $this->OnRaw($from, $msg);
            });
            return;
        }

        $event = $message['event'];
        $data = $message['data'] ?? null;
        $id = isset($message['id']) && is_scalar($message['id']) ? $message['id'] : null;

        if ($event === 'ping') {
            $this->Send($from, 'pong', $data, $id);
            return;
        }
        if (!isset($this->events[$event])) {
            $this->SendError($from, "Unknown event '{$event}'.", 404, $id);
            return;
        }

        $this->Guard($from, function () use ($from, $event, $data, $message, $id) {
            $result = call_user_func($this->events[$event], $from, $data, $message);
            if ($result !== null) {
                $this->Send($from, $event, $result, $id);
            }
        }, $id);
    }

    /**
     * @param ConnectionInterface $conn
     */
    public function onClose(ConnectionInterface $conn)
    {
        if (!$this->clients->contains($conn)) {
            return;
        }
        $this->Guard(null, function () use ($conn) {
            $this->OnDisconnect($conn);
        });
        $this->Forget($conn);
        $this->Output("disconnected #{$this->Id($conn)} ({$this->Count()} online)");
    }

    /**
     * Transport errors reported by ratchet. Handler errors never get here, see Guard.
     *
     * @param ConnectionInterface $conn
     * @param Exception $e
     */
    public function onError(ConnectionInterface $conn, Exception $e)
    {
        $this->Report($conn, $e);
        $conn->close(1011);
    }

    #endregion

    #region internals

    /**
     * Run app code so an exception or php error fails only the current message:
     * it is logged, the client gets an error event and the server keeps running.
     *
     * @param ConnectionInterface|null $conn
     * @param callable $callback
     * @param string|int|null $id
     * @return bool false when the callback failed
     */
    private function Guard($conn, callable $callback, $id = null)
    {
        try {
            $callback();
            return true;
        } catch (Throwable $error) {
            $errorId = $this->Report($conn, $error);
            if ($conn !== null) {
                //exceptions thrown on purpose explain themselves; php errors are internal
                $public = $error instanceof Exception && !$error instanceof ErrorException;
                $message = $public || !$this->IsProduction() ? $error->getMessage() : 'Internal server error.';
                $this->SendError($conn, $message, $error->getCode(), $id, $errorId);
            }
            try {
                $this->OnFailure($conn, $error);
            } catch (Throwable $ignored) {
            }
            return false;
        }
    }

    /**
     * @param ConnectionInterface|null $conn
     * @param Throwable $error
     * @return string error id
     */
    private function Report($conn, Throwable $error)
    {
        $errorId = bin2hex(random_bytes(6));
        $who = $conn !== null ? "#{$this->Id($conn)}" : 'server';
        $this->Output(sprintf('error %s %s: %s: %s at %s:%d', $errorId, $who, get_class($error),
            $error->getMessage(), $error->getFile(), $error->getLine()), true);

        try {
            $this->log(LogLevel::ERROR, $error->getMessage(), [
                'ErrorId' => $errorId,
                'Type' => get_class($error),
                'Message' => $error->getMessage(),
                'File' => $error->getFile(),
                'LineNumber' => $error->getLine(),
                'Connection' => $who,
            ]);
        } catch (Throwable $ignored) {
            //a broken logger must not stop the server
        }
        return $errorId;
    }

    /**
     * @param ConnectionInterface $conn
     * @param string $message
     * @param int|string $code
     * @param string|int|null $id
     * @param string|null $errorId
     */
    private function SendError(ConnectionInterface $conn, $message, $code = 0, $id = null, $errorId = null)
    {
        $data = ['message' => $message, 'code' => $code];
        if ($errorId !== null) {
            $data['error_id'] = $errorId;
        }
        $this->Send($conn, 'error', $data, $id);
    }

    /**
     * @param string $event
     * @param mixed $data
     * @param string|int|null $id
     * @return string
     */
    private function Encode($event, $data, $id = null)
    {
        $message = ['event' => (string)$event, 'data' => $data];
        if ($id !== null) {
            $message['id'] = $id;
        }
        $json = json_encode($message, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE
            | JSON_INVALID_UTF8_SUBSTITUTE | JSON_PARTIAL_OUTPUT_ON_ERROR);
        return $json === false ? '{"event":"error","data":{"message":"Could not encode message."}}' : $json;
    }

    /**
     * @param ConnectionInterface $conn
     */
    private function Forget(ConnectionInterface $conn)
    {
        if (!$this->clients->contains($conn)) {
            return;
        }
        foreach (array_keys($this->clients[$conn]['rooms']) as $room) {
            $this->Leave($conn, $room);
        }
        $this->clients->detach($conn);
    }

    /**
     * Error handler while serving: php warnings and notices become exceptions,
     * caught by Guard for the message that caused them.
     *
     * @param int $severity
     * @param string $message
     * @param string $file
     * @param int $line
     * @return bool
     * @throws ErrorException
     */
    public function ErrorToException($severity, $message, $file, $line)
    {
        if (!(error_reporting() & $severity)) {
            return true;
        }
        if ($severity === E_DEPRECATED || $severity === E_USER_DEPRECATED) {
            error_log(sprintf('PHP Deprecated: %s in %s on line %d', $message, $file, $line));
            return true;
        }
        throw new ErrorException($message, 0, $severity, $file, $line);
    }

    /**
     * Close clients cleanly on Ctrl+C / SIGTERM when the pcntl extension is available.
     */
    private function StopOnSignals()
    {
        if (!function_exists('pcntl_signal') || !defined('SIGINT') || !defined('SIGTERM')) {
            return;
        }
        $stop = function () {
            $this->Stop();
        };
        $this->loop->addSignal(SIGINT, $stop);
        $this->loop->addSignal(SIGTERM, $stop);
    }

    /**
     * @return bool
     */
    private function IsProduction()
    {
        return Framework::$factory === null || Framework::$factory->getEnvironment() === 'PROD';
    }

    /**
     * @param string $text
     * @param bool $error
     */
    private function Output($text, $error = false)
    {
        if (!$this->VERBOSE) {
            return;
        }
        $line = '[' . date('Y-m-d H:i:s') . "] {$text}" . PHP_EOL;
        if ($error && defined('STDERR')) {
            fwrite(STDERR, $line);
        } elseif (defined('STDOUT')) {
            fwrite(STDOUT, $line);
        } else {
            echo $line;
        }
    }

    #endregion
}
