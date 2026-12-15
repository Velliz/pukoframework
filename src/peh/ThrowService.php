<?php
/**
 * pukoframework.
 * MVC PHP Framework for quick and fast PHP Application Development.
 * Copyright (c) 2016, Didit Velliz
 *
 * @author Didit Velliz
 * @link https://github.com/velliz/pukoframework
 * @since Version 1.0.2
 */

namespace pukoframework\peh;

use Exception;
use Throwable;
use pukoframework\log\LoggerAwareInterface;
use pukoframework\log\LoggerInterface;
use pukoframework\log\LogLevel;

/**
 * Class ThrowService
 * @package pukoframework\peh
 */
class ThrowService extends Exception
    implements PukoException, LoggerAwareInterface
{

    use ErrorFilter;
    use ErrorInfo;

    /**
     * @var string
     */
    var $message;

    /**
     * @var LoggerInterface
     */
    var $logger;

    /**
     * PukoException constructor.
     * @param string $message
     */
    public function __construct($message)
    {
        $this->message = $message;
        parent::__construct($message, PukoException::service);
    }

    /**
     * @param Throwable $error
     */
    public function ExceptionHandler($error)
    {
        $emg = $this->ThrowableDetails($error, PukoException::value);
        $this->LogError(LogLevel::ALERT, $error->getMessage(), $emg);

        //exceptions thrown by the application keep 403, php engine errors (TypeError ...) are 500
        $status = $error instanceof Exception ? 403 : 500;
        die($this->Render($emg, 'error', $status));
    }

    /**
     * @param $error
     * @param $message
     * @param $file
     * @param $line
     * @return bool|void
     */
    public function ErrorHandler($error, $message, $file, $line)
    {
        if ($this->IsIgnorableError($error, $message, $file, $line)) {
            return true;
        }
        $trace = $this->ErrorBacktrace();

        $emg = $this->PhpErrorDetails($error, $message, $file, $line, $this->getCode(), $trace);
        $this->LogError(LogLevel::ERROR, $message, $emg);

        die($this->Render($emg, 'failed', 500));
    }

    /**
     * @param array $error
     */
    public function FatalHandler(array $error)
    {
        $emg = $this->PhpErrorDetails($error['type'], $error['message'], $error['file'], $error['line'], $this->getCode());
        $this->LogError(LogLevel::CRITICAL, $error['message'], $emg);

        echo $this->Render($emg, 'failed', 500);
    }

    /**
     * @param array $emg
     * @param string $status
     * @param int $httpStatus
     * @return string
     */
    private function Render(array $emg, $status, $httpStatus): string
    {
        $this->ClearOutput();
        $this->SendHeaders($httpStatus, 'application/json');

        //error_code and message are kept for older clients
        $exception = array_merge([
            'error_code' => $emg['ErrorCode'],
            'message' => $emg['Message'],
        ], $this->ProductionSafe($emg));

        return self::Json([
            'status' => $status,
            'exception' => $exception,
        ]);
    }

    /**
     * @param LoggerInterface $logger
     * @return mixed
     */
    public function setLogger(LoggerInterface $logger)
    {
        $this->logger = $logger;
        $this->HandleFatalErrors();
        return $this->logger;
    }
}
