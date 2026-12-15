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

use Exception;
use Throwable;
use pukoframework\Framework;
use pukoframework\log\LoggerInterface;

/**
 * Trait ErrorInfo
 * @package pukoframework\peh
 *
 * Collects the details of an exception or a PHP error in one shape for
 * ThrowService (json), ThrowView (html) and ThrowConsole (text):
 *
 * ErrorId     short id shown to the client and written to the log, to find one in the other
 * ErrorCode   puko error code (kept as before)
 * Type        exception class, or the PHP error severity such as E_WARNING
 * Message     error message
 * File        file where it happened
 * LineNumber  line where it happened
 * Request     http method and uri, or the cli command
 * Stacktrace  frames without their arguments (no secrets, always json safe)
 * Previous    chained exceptions ($previous)
 *
 * File, LineNumber, Request, Stacktrace and Previous are hidden when the environment is PROD.
 */
trait ErrorInfo
{

    /**
     * @var string
     */
    protected $errorId = '';

    /**
     * @param Throwable $error
     * @param int $errorCode
     * @return array
     */
    protected function ThrowableDetails($error, $errorCode): array
    {
        $emg['ErrorId'] = $this->NewErrorId();
        $emg['ErrorCode'] = $errorCode;
        $emg['Type'] = get_class($error);
        if ($error->getCode() !== 0 && $error->getCode() !== $errorCode) {
            $emg['ExceptionCode'] = $error->getCode();
        }
        $emg['Message'] = $error->getMessage();
        $emg['File'] = $error->getFile();
        $emg['LineNumber'] = $error->getLine();
        $emg['Request'] = $this->RequestInfo();
        $emg['Stacktrace'] = $this->CleanTrace($error->getTrace());

        $previous = [];
        $chained = $error->getPrevious();
        while ($chained !== null && count($previous) < 10) {
            $previous[] = [
                'Type' => get_class($chained),
                'Code' => $chained->getCode(),
                'Message' => $chained->getMessage(),
                'File' => $chained->getFile(),
                'LineNumber' => $chained->getLine(),
            ];
            $chained = $chained->getPrevious();
        }
        if (count($previous) > 0) {
            $emg['Previous'] = $previous;
        }

        if ($error instanceof ValueException && count($error->getValidations()) > 0) {
            $emg['Validations'] = $error->getValidations();
        }
        return $emg;
    }

    /**
     * @param int $severity
     * @param string $message
     * @param string $file
     * @param int $line
     * @param int $errorCode
     * @param array $trace
     * @return array
     */
    protected function PhpErrorDetails($severity, $message, $file, $line, $errorCode, array $trace = []): array
    {
        $emg['ErrorId'] = $this->NewErrorId();
        $emg['ErrorCode'] = $errorCode;
        $emg['Type'] = self::SeverityName((int)$severity);
        $emg['Message'] = $message;
        $emg['File'] = $file;
        $emg['LineNumber'] = $line;
        $emg['Request'] = $this->RequestInfo();
        $emg['Stacktrace'] = $this->CleanTrace($trace);
        return $emg;
    }

    /**
     * The backtrace of the code that raised a PHP error, without the error handler frames.
     * Call it first thing inside ErrorHandler.
     *
     * @return array
     */
    protected function ErrorBacktrace(): array
    {
        $trace = debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS);
        //drop this function and the ErrorHandler frame
        return array_slice($trace, 2);
    }

    /**
     * @param array $trace
     * @return array
     */
    protected function CleanTrace(array $trace): array
    {
        $clean = [];
        foreach ($trace as $no => $frame) {
            $call = '';
            if (isset($frame['class'])) {
                $call .= $frame['class'] . ($frame['type'] ?? '::');
            }
            $call .= ($frame['function'] ?? '') . '()';

            $clean[] = [
                'no' => $no,
                'file' => $frame['file'] ?? '[internal]',
                'line' => $frame['line'] ?? 0,
                'class' => $frame['class'] ?? '',
                'type' => $frame['type'] ?? '',
                'function' => $frame['function'] ?? '',
                'call' => $call,
            ];
        }
        return $clean;
    }

    /**
     * @param array $emg
     * @return array
     */
    protected function ProductionSafe(array $emg): array
    {
        if ($this->IsProduction()) {
            unset($emg['File']);
            unset($emg['LineNumber']);
            unset($emg['Request']);
            unset($emg['Stacktrace']);
            unset($emg['Previous']);
        }
        return $emg;
    }

    /**
     * Unknown environment (error before the factory is set) is treated as production.
     * @return bool
     */
    protected function IsProduction(): bool
    {
        if (!isset(Framework::$factory) || Framework::$factory === null) {
            return true;
        }
        return Framework::$factory->getEnvironment() === 'PROD';
    }

    /**
     * @return string
     */
    protected function NewErrorId(): string
    {
        try {
            $this->errorId = bin2hex(random_bytes(6));
        } catch (Exception $ex) {
            $this->errorId = substr(md5(uniqid('', true)), 0, 12);
        }
        return $this->errorId;
    }

    /**
     * @return string
     */
    protected function RequestInfo(): string
    {
        if (PHP_SAPI === 'cli') {
            return 'cli ' . implode(' ', $_SERVER['argv'] ?? []);
        }
        $method = $_SERVER['REQUEST_METHOD'] ?? '';
        $uri = $_SERVER['REQUEST_URI'] ?? '';
        return trim("{$method} {$uri}");
    }

    /**
     * Log without failing when no logger was set, or when the logger itself fails.
     *
     * @param string $level
     * @param string $message
     * @param array $context
     */
    protected function LogError($level, $message, array $context)
    {
        if (!isset($this->logger) || !$this->logger instanceof LoggerInterface) {
            error_log(sprintf('[%s] %s %s in %s:%s', $level, $context['ErrorId'] ?? '', $message,
                $context['File'] ?? '', $context['LineNumber'] ?? ''));
            return;
        }
        try {
            $this->logger->log($level, $message, $context);
        } catch (Throwable $ex) {
            error_log(sprintf('[%s] %s %s (logger failed: %s)', $level, $context['ErrorId'] ?? '', $message,
                $ex->getMessage()));
        }
    }

    /**
     * Drop output printed before the error so it does not break the json or html response.
     */
    protected function ClearOutput()
    {
        while (ob_get_level() > 0) {
            if (!@ob_end_clean()) {
                break;
            }
        }
    }

    /**
     * @param int $status
     * @param string $contentType
     */
    protected function SendHeaders($status, $contentType)
    {
        if (PHP_SAPI === 'cli' || headers_sent()) {
            return;
        }
        http_response_code($status);
        header('Author: Puko Framework');
        header("Content-Type: {$contentType}");
        if ($this->errorId !== '') {
            header("X-Error-Id: {$this->errorId}");
        }
    }

    /**
     * @param array $data
     * @return string
     */
    protected static function Json(array $data): string
    {
        $flags = JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE | JSON_PARTIAL_OUTPUT_ON_ERROR;
        $json = json_encode($data, $flags);
        if ($json === false) {
            $json = json_encode([
                'status' => 'error',
                'exception' => ['Message' => 'Error details could not be encoded: ' . json_last_error_msg()],
            ]);
        }
        return $json;
    }

    /**
     * Turn errors that error handlers never receive (out of memory, parse errors in included files,
     * maximum execution time, ...) into a normal error response. Called by setLogger.
     */
    protected function HandleFatalErrors()
    {
        FatalErrorHandler::Register($this);
    }

    /**
     * Render a fatal error found at shutdown. Must print the response without calling exit.
     *
     * @param array $error from error_get_last()
     */
    abstract public function FatalHandler(array $error);

    /**
     * @param int $severity
     * @return string
     */
    protected static function SeverityName(int $severity): string
    {
        $names = [
            E_ERROR => 'E_ERROR',
            E_WARNING => 'E_WARNING',
            E_PARSE => 'E_PARSE',
            E_NOTICE => 'E_NOTICE',
            E_CORE_ERROR => 'E_CORE_ERROR',
            E_CORE_WARNING => 'E_CORE_WARNING',
            E_COMPILE_ERROR => 'E_COMPILE_ERROR',
            E_COMPILE_WARNING => 'E_COMPILE_WARNING',
            E_USER_ERROR => 'E_USER_ERROR',
            E_USER_WARNING => 'E_USER_WARNING',
            E_USER_NOTICE => 'E_USER_NOTICE',
            E_RECOVERABLE_ERROR => 'E_RECOVERABLE_ERROR',
            E_DEPRECATED => 'E_DEPRECATED',
            E_USER_DEPRECATED => 'E_USER_DEPRECATED',
        ];
        return $names[$severity] ?? "E_UNKNOWN({$severity})";
    }

}
