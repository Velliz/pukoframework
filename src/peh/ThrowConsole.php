<?php
/**
 * pukoframework.
 * MVC PHP Framework for quick and fast PHP Application Development.
 * Copyright (c) 2016, Didit Velliz
 *
 * @author Didit Velliz
 * @link https://github.com/velliz/pukoframework
 * @since Version 1.1.6
 */

namespace pukoframework\peh;

use Exception;
use Throwable;
use pukoframework\log\LoggerAwareInterface;
use pukoframework\log\LoggerInterface;
use pukoframework\log\LogLevel;

/**
 * Class ThrowConsole
 * @package pukoframework\peh
 */
class ThrowConsole extends Exception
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
        parent::__construct($message, PukoException::console);
    }

    /**
     * @param Throwable $error
     */
    public function ExceptionHandler($error)
    {
        $emg = $this->ThrowableDetails($error, PukoException::value);
        $this->LogError(LogLevel::ALERT, $error->getMessage(), $emg);

        $this->Write($emg, 'EXCEPTION');
        exit(1);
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

        $this->Write($emg, 'ERROR');
        exit(1);
    }

    /**
     * @param array $error
     */
    public function FatalHandler(array $error)
    {
        $emg = $this->PhpErrorDetails($error['type'], $error['message'], $error['file'], $error['line'], $this->getCode());
        $this->LogError(LogLevel::CRITICAL, $error['message'], $emg);

        $this->Write($emg, 'FATAL');
    }

    /**
     * Readable text on STDERR, so it does not mix with the command output.
     *
     * [ERROR] E_WARNING (1014) id 3f2a9c1b7d4e
     * Undefined variable $total
     *   at /app/controller/console/Report.php:42
     *   request: cli index.php console/report
     *
     * Stack trace:
     *   #0 /app/vendor/.../Framework.php(180): controller\console\Report->main()
     *
     * @param array $emg
     * @param string $label
     */
    private function Write(array $emg, $label)
    {
        $emg = $this->ProductionSafe($emg);

        $code = $emg['ErrorCode'] . (isset($emg['ExceptionCode']) ? "/{$emg['ExceptionCode']}" : '');
        $text = "[{$label}] {$emg['Type']} ({$code}) id {$emg['ErrorId']}" . PHP_EOL;
        $text .= $emg['Message'] . PHP_EOL;
        if (isset($emg['File'])) {
            $text .= "  at {$emg['File']}:{$emg['LineNumber']}" . PHP_EOL;
        }
        if (isset($emg['Request'])) {
            $text .= "  request: {$emg['Request']}" . PHP_EOL;
        }
        if (isset($emg['Validations'])) {
            $text .= PHP_EOL . 'Validations:' . PHP_EOL;
            foreach ($emg['Validations'] as $key => $value) {
                $value = is_scalar($value) ? $value : json_encode($value);
                $text .= "  {$key}: {$value}" . PHP_EOL;
            }
        }
        if (isset($emg['Previous'])) {
            $text .= PHP_EOL . 'Caused by:' . PHP_EOL;
            foreach ($emg['Previous'] as $previous) {
                $text .= "  {$previous['Type']}: {$previous['Message']} at {$previous['File']}:{$previous['LineNumber']}" . PHP_EOL;
            }
        }
        if (!empty($emg['Stacktrace'])) {
            $text .= PHP_EOL . 'Stack trace:' . PHP_EOL;
            foreach ($emg['Stacktrace'] as $frame) {
                $text .= "  #{$frame['no']} {$frame['file']}({$frame['line']}): {$frame['call']}" . PHP_EOL;
            }
        }

        if (defined('STDERR')) {
            fwrite(STDERR, $text);
        } else {
            echo $text;
        }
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