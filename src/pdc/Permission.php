<?php
/**
 * pukoframework.
 * MVC PHP Framework for quick and fast PHP Application Development.
 * Copyright (c) 2018, Didit Velliz
 *
 * @author Didit Velliz
 * @link https://github.com/velliz/pukoframework
 * @since Version 1.1.3
 */

namespace pukoframework\pdc;

use Exception;
use pte\exception\PteException;
use pte\Pte;
use pukoframework\auth\Bearer;
use pukoframework\auth\Cookies;
use pukoframework\auth\PukoAuth;
use pukoframework\auth\Session;
use pukoframework\config\Config;
use pukoframework\Framework;
use pukoframework\Response;

/**
 * Class Permission
 * @package pukoframework\pdc
 */
class Permission implements Pdc
{

    var $key;

    /**
     * @var Session|Cookies|Bearer
     */
    var $provider;

    /**
     * @var \pukoframework\auth\Auth
     */
    var $classes;

    var $dataKey;
    var $permission;

    /**
     * @var PukoAuth
     */
    var $AuthClass;

    /**
     * Provider names that can be used instead of a class name.
     */
    const PROVIDERS = [
        'session' => Session::class,
        'cookies' => Cookies::class,
        'bearer' => Bearer::class,
    ];

    /**
     * Full form, provider and auth class in the comment:
     *   #Permission Provider@AuthClass dataKey@PERMISSIONS
     *   #Permission \pukoframework\auth\Bearer@\plugins\auth\MyAuth permissions@PEGAWAI
     *   #Permission bearer@\plugins\auth\MyAuth permissions@PEGAWAI
     *
     * Short forms, provider and auth class (and the data key) from config/permission.php:
     *   #Permission PEGAWAI
     *   #Permission roles@ADMIN           another data key than the configured one
     *
     *   //config/permission.php
     *   return [
     *       'provider' => 'bearer',                        //session, cookies, bearer or a provider class
     *       'auth' => \plugins\auth\MyAuth::class,
     *       'key' => 'permissions',                        //optional, default 'permissions'
     *   ];
     *
     * PERMISSIONS: "." means all of, "|" means any of, and "." binds weaker than "|":
     *   ADMIN               ADMIN
     *   ADMIN.EDITOR        ADMIN and EDITOR
     *   ADMIN|EDITOR        ADMIN or EDITOR
     *   ADMIN|EDITOR.AUDIT  (ADMIN or EDITOR) and AUDIT
     *
     * $this->permission holds the groups: [['ADMIN', 'EDITOR'], ['AUDIT']]
     * every group must match, a group matches when the user has any permission in it.
     *
     * @param $clause
     * @param $command
     * @param $value
     * @throws Exception when the doc comment or the config is malformed
     */
    public function SetCommand($clause, $command, $value)
    {
        $this->key = $clause;
        $command = trim((string)$command);
        $value = trim((string)$value);

        if ($value !== '') {
            $this->ParseFullForm($command, $value);
        } else {
            $this->ParseShortForm($command);
        }

        //short provider names, unless the application has a class with that name itself
        if (isset(self::PROVIDERS[strtolower($this->provider)]) && !class_exists($this->provider)) {
            $this->provider = self::PROVIDERS[strtolower($this->provider)];
        }
    }

    /**
     * #Permission Provider@AuthClass dataKey@PERMISSIONS
     *
     * @param string $command
     * @param string $value
     * @throws Exception
     */
    private function ParseFullForm($command, $value)
    {
        $com = explode('@', $command, 2);
        if (count($com) !== 2 || trim($com[0]) === '' || trim($com[1]) === '') {
            throw new Exception(sprintf(
                'Puko Error (PDC-PERM01) #Permission %s %s: the command must be Provider@AuthClass, e.g. bearer@\plugins\auth\UserAuth.',
                $command, $value
            ));
        }
        $this->provider = trim($com[0]);
        $this->classes = trim($com[1]);

        $val = explode('@', $value, 2);
        if (count($val) !== 2 || trim($val[0]) === '') {
            throw new Exception(sprintf(
                'Puko Error (PDC-PERM02) #Permission %s %s: the value must be dataKey@PERMISSION, e.g. roles@ADMIN or roles@ADMIN|EDITOR.',
                $command, $value
            ));
        }
        $this->dataKey = trim($val[0]);
        $this->permission = $this->ParsePermissions($val[1], "{$command} {$value}");
    }

    /**
     * #Permission PERMISSIONS or #Permission dataKey@PERMISSIONS, the rest from config/permission.php
     *
     * @param string $command
     * @throws Exception
     */
    private function ParseShortForm($command)
    {
        //a backslash means a class: the full form with its permission part missing
        if (strpos($command, '\\') !== false) {
            throw new Exception(sprintf(
                'Puko Error (PDC-PERM02) #Permission %s: the permissions are missing, e.g. #Permission %s permissions@ADMIN.',
                $command, $command
            ));
        }

        $config = $this->Config();
        if (empty($config['provider']) || empty($config['auth'])) {
            throw new Exception(sprintf(
                'Puko Error (PDC-PERM04) #Permission %s: the short form needs config/permission.php with "provider" and "auth", or use the full form #Permission Provider@AuthClass dataKey@PERMISSION.',
                $command
            ));
        }
        $this->provider = (string)$config['provider'];
        $this->classes = (string)$config['auth'];
        $this->dataKey = !empty($config['key']) ? (string)$config['key'] : 'permissions';

        $permissions = $command;
        if (strpos($command, '@') !== false) {
            list($dataKey, $permissions) = explode('@', $command, 2);
            if (trim($dataKey) === '') {
                throw new Exception(sprintf(
                    'Puko Error (PDC-PERM02) #Permission %s: the data key before "@" is empty.', $command
                ));
            }
            $this->dataKey = trim($dataKey);
        }
        $this->permission = $this->ParsePermissions($permissions, $command);
    }

    /**
     * @param string $permissions e.g. ADMIN|EDITOR.AUDIT
     * @param string $source the comment, for the error message
     * @return array
     * @throws Exception
     */
    private function ParsePermissions($permissions, $source)
    {
        $groups = [];
        foreach (explode('.', (string)$permissions) as $group) {
            $anyOf = array_values(array_filter(array_map('trim', explode('|', $group)), 'strlen'));
            if (count($anyOf) > 0) {
                $groups[] = $anyOf;
            }
        }
        if (count($groups) === 0) {
            throw new Exception(sprintf(
                'Puko Error (PDC-PERM03) #Permission %s: no permission is named.', $source
            ));
        }
        return $groups;
    }

    /**
     * @return array
     */
    private function Config()
    {
        if (Framework::$factory === null) {
            return [];
        }
        $config = Config::Data('permission');
        return is_array($config) ? $config : [];
    }

    /**
     * @param Response &$response
     * @throws PteException
     * @throws Exception
     *
     * @return mixed
     * @throws PteException
     */
    public function SetStrategy(Response &$response)
    {
        if (($_SERVER['REQUEST_METHOD'] ?? '') === 'OPTIONS') {
            return true;
        }

        foreach (['provider' => $this->provider, 'auth class' => $this->classes] as $what => $class) {
            if (!class_exists($class)) {
                throw new Exception(sprintf('Puko Error (PDC-PERM05) #Permission %s %s not found.', $what, $class));
            }
        }

        //not logged in, or the session/token expired
        try {
            $this->AuthClass = $this->provider::Get($this->classes::Instance())->GetLoginData();
        } catch (Exception $ex) {
            $this->Deny($response, $ex->getMessage() !== '' ? $ex->getMessage() : 'Login required to complete the operation');
        }

        $granted = $this->GrantedPermissions($this->AuthClass, $this->dataKey);
        foreach ($this->permission as $anyOf) {
            if (count(array_intersect($anyOf, $granted)) === 0) {
                $this->PermissionDenied($response, implode(' or ', $anyOf));
            }
        }

        header('Cache-Control: must-revalidate');
        header('Cache-Control: no-cache');
        return true;
    }

    /**
     * The user's permissions as strings. Missing or unreadable data means no permissions.
     *
     * @param mixed $loginData array or object returned by the auth class GetLoginData()
     * @param string $dataKey
     * @return string[]
     */
    private function GrantedPermissions($loginData, $dataKey): array
    {
        $value = null;
        if (is_array($loginData) || $loginData instanceof \ArrayAccess) {
            $value = $loginData[$dataKey] ?? null;
        } elseif (is_object($loginData)) {
            $value = $loginData->{$dataKey} ?? null;
        }

        if (is_scalar($value)) {
            $value = [$value];
        }
        if (!is_array($value)) {
            return [];
        }

        $granted = [];
        foreach ($value as $item) {
            if (is_scalar($item)) {
                //compare as strings: no loose matches such as 0 == "ADMIN" on old php
                $granted[] = (string)$item;
            }
        }
        return $granted;
    }

    /**
     * @param Response $response
     * @param string $permission
     * @throws PteException
     */
    private function PermissionDenied(Response &$response, $permission = '')
    {
        $this->Deny($response, sprintf('Permission %s required to complete the operation', $permission));
    }

    /**
     * Respond 401 with the message and stop.
     *
     * @param Response $response
     * @param string $message
     * @throws PteException
     */
    private function Deny(Response &$response, $message)
    {
        $render = new Pte(false);
        if ($response->useMasterLayout) {
            $render->SetMaster($response->htmlMaster);
        }

        $data = array(
            'status' => 'error',
            'exception' => array(
                'Message' => $message
            )
        );

        http_response_code(401);
        header('Cache-Control: must-revalidate');
        header('Cache-Control: no-cache');

        $render->SetValue($data);
        if ($response->useHtmlLayout) {
            $render->SetHtml(sprintf('%s/assets/system/permission.html', Framework::$factory->getRoot()));
            echo $render->Output(null, Pte::VIEW_HTML);
        } else {
            echo $render->Output(null, Pte::VIEW_JSON);
        }
        exit();
    }
}