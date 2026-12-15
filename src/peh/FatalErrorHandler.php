<?php
/**
 * pukoframework.
 * MVC PHP Framework for quick and fast PHP Application Development.
 * Copyright (c) 2016, Didit Velliz
 *
 * @author Didit Velliz
 * @link https://github.com/velliz/pukoframework
 * @since Version 1.5.0
 */

namespace pukoframework\peh;

use Throwable;

/**
 * Class FatalErrorHandler
 * @package pukoframework\peh
 *
 * Fatal errors (out of memory, maximum execution time, parse errors in included files)
 * never reach set_error_handler. This shutdown hook hands them to the active
 * ThrowService / ThrowView / ThrowConsole so the client still gets an error response.
 */
final class FatalErrorHandler
{

    const FATAL = E_ERROR | E_PARSE | E_CORE_ERROR | E_COMPILE_ERROR | E_USER_ERROR | E_RECOVERABLE_ERROR;

    /**
     * @var object|null the handler registered last, like set_error_handler
     */
    private static $handler = null;

    /**
     * @var bool
     */
    private static $registered = false;

    /**
     * @param object $handler an object with a FatalHandler(array $error) method
     */
    public static function Register($handler)
    {
        self::$handler = $handler;
        if (!self::$registered) {
            self::$registered = true;
            register_shutdown_function([self::class, 'Shutdown']);
            //the handler renders fatal errors itself; php's own "Fatal error" text would be
            //printed first, send the headers and break the json/html response.
            //log_errors still writes them to the php error log.
            ini_set('display_errors', '0');
        }
    }

    public static function Shutdown()
    {
        $error = error_get_last();
        if ($error === null || !($error['type'] & self::FATAL) || self::$handler === null) {
            return;
        }
        try {
            self::$handler->FatalHandler($error);
        } catch (Throwable $ex) {
            error_log('Puko fatal error handler failed: ' . $ex->getMessage());
        }
    }

}
