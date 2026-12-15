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
use pte\CustomRender;
use pte\exception\PteException as PteExceptionAlias;
use pte\exception\PteException;
use pte\Pte;
use pukoframework\Framework;
use pukoframework\log\LoggerAwareInterface;
use pukoframework\log\LoggerInterface;
use pukoframework\log\LogLevel;
use pukoframework\Response;

/**
 * Class ThrowView
 * @package pukoframework\peh
 */
class ThrowView extends Exception implements
    PukoException, CustomRender, LoggerAwareInterface
{

    use ErrorFilter;
    use ErrorInfo;

    /**
     * @var Pte
     */
    private $render;

    /**
     * @var string
     */
    public $system_html;

    /**
     * @var string
     */
    public $message;

    /**
     * @var string
     */
    var $fn;

    /**
     * @var string
     */
    var $param;

    /**
     * @var LoggerInterface
     */
    private $logger;

    /**
     * PukoException constructor.
     *
     * @param string $message
     * @param Response $response
     */
    public function __construct($message, Response $response)
    {
        parent::__construct($message, PukoException::view);

        $this->system_html = (Framework::$factory !== null ? Framework::$factory->getRoot() : '') . '/assets/system/';
        $this->message = $message;

        $response->useMasterLayout = false;
        $this->render = new Pte(false);
    }

    /**
     * @param Throwable $error
     * @return mixed|void
     * @throws PteException
     */
    public function ExceptionHandler($error)
    {
        $emg = $this->ThrowableDetails($error, PukoException::value);
        $this->LogError(LogLevel::ALERT, $error->getMessage(), $emg);

        $status = $error instanceof Exception ? 200 : 500;
        die($this->Render($emg, 'exception.html', $status));
    }

    /**
     * @param $error
     * @param $message
     * @param $file
     * @param $line
     * @return mixed|void
     * @throws PteExceptionAlias
     */
    public function ErrorHandler($error, $message, $file, $line)
    {
        if ($this->IsIgnorableError($error, $message, $file, $line)) {
            return true;
        }
        $trace = $this->ErrorBacktrace();

        $emg = $this->PhpErrorDetails($error, $message, $file, $line, $this->getCode(), $trace);
        $this->LogError(LogLevel::ERROR, $message, $emg);

        die($this->Render($emg, 'error.html', 500));
    }

    /**
     * @param array $error
     */
    public function FatalHandler(array $error)
    {
        $emg = $this->PhpErrorDetails($error['type'], $error['message'], $error['file'], $error['line'], $this->getCode());
        $this->LogError(LogLevel::CRITICAL, $error['message'], $emg);

        try {
            echo $this->Render($emg, 'error.html', 500);
        } catch (Throwable $ex) {
            echo htmlspecialchars("Error {$emg['ErrorId']}: " . ($this->IsProduction() ? 'Internal server error' : $emg['Message']));
        }
    }

    /**
     * @param array $emg
     * @param string $template
     * @param int $httpStatus
     * @return string
     * @throws PteException
     */
    private function Render(array $emg, $template, $httpStatus): string
    {
        $this->ClearOutput();
        $this->SendHeaders($httpStatus, 'text/html; charset=utf-8');

        $emg = $this->ProductionSafe($emg);
        //previous, request and validations are flattened to text for the templates
        if (isset($emg['Previous'])) {
            $lines = [];
            foreach ($emg['Previous'] as $previous) {
                $lines[] = "{$previous['Type']}: {$previous['Message']} ({$previous['File']}:{$previous['LineNumber']})";
            }
            $emg['PreviousText'] = implode("\n", $lines);
        }

        $this->render->SetHtml($this->system_html . $template);
        $this->render->SetValue($emg);
        return $this->render->Output($this);
    }

    /**
     * @param $fnName
     * @param $paramArray
     */
    public function RegisterFunction($fnName, $paramArray)
    {
        $this->fn = $fnName;
        $this->param = $paramArray;
    }

    /**
     * @param null $data
     * @param string $template
     * @param bool $templateBinary
     * @return string
     */
    public function Parse($data = null, $template = '', $templateBinary = false)
    {
        if ($this->fn === 'url') {
            return Framework::$factory->getBase() . $this->param;
        }
        return '';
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
