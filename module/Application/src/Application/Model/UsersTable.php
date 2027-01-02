<?php

namespace Application\Model;

use App\Db\DataTables;
use Application\Session\Container;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\ParameterType;
use Application\Model\GlobalTable;
use Application\Model\EventLogTable;
use Application\Service\CommonService;
use App\Upload\UploadedImage;
use Application\Model\UserLocationMapTable;

class UsersTable
{
    private readonly Connection $db;

    public function __construct(Connection $db)
    {
        $this->db = $db;
    }


    /** Failed logins for one username that block further tries. */
    public const MAX_FAILED_LOGINS = 5;

    /** How far back failed logins are counted, in minutes. */
    public const FAILED_LOGIN_WINDOW_MINUTES = 15;

    /** Reason logged for a try refused because of earlier failures. */
    private const TOO_MANY_ATTEMPTS = 'too many attempts';

    public function login($params, $configResult)
    {
        $container = new Container('alert');
        $username = (string) $params['username'];

        $trackTable = new EventLogTable($this->db);

        // Checked before the user lookup and password_verify(), so a blocked
        // username costs no bcrypt work and gets the same answer whether or
        // not it exists.
        if ($this->recentFailedLogins($username) >= self::MAX_FAILED_LOGINS) {
            $this->logFailedLogin($trackTable, $username, self::TOO_MANY_ATTEMPTS);
            $container->alertMsg = 'Please check your login credentials';
            return 'login';
        }

        $sResult = $this->db->fetchAssociative(
            "SELECT u.*, urm.role_id, r.role_name, r.role_code
            FROM users u
            JOIN user_role_map urm ON urm.user_id = u.id
            JOIN roles r ON r.role_id = urm.role_id
            WHERE u.login = ? AND u.status = 'active'",
            [$username]
        );

        $passwordValidation = false;
        if ($sResult) {
            $passwordValidation = password_verify($params['password'], $sResult['password']);
        }

        if ($sResult && $passwordValidation) {
            $this->db->update('users', ['last_login_datetime' => CommonService::getDateTime()], ['id' => $sResult['id']]);
            return $this->userEventLog($sResult);
        } else {
            $this->logFailedLogin($trackTable, $username, $sResult ? 'invalid password' : 'unknown user');
            $container->alertMsg = 'Please check your login credentials';
            return 'login';
        }
    }

    /**
     * Failed logins for this username in the last FAILED_LOGIN_WINDOW_MINUTES.
     * Tries refused for too many attempts are not counted, so the block ends
     * once the oldest of the counted failures is older than the window, even
     * if someone keeps trying meanwhile.
     */
    private function recentFailedLogins(string $username): int
    {
        $since = (new \DateTimeImmutable(CommonService::getDateTime()))
            ->modify('-' . self::FAILED_LOGIN_WINDOW_MINUTES . ' minutes')
            ->format('Y-m-d H:i:s');

        return (int) $this->db->fetchOne(
            "SELECT COUNT(*) FROM event_log
            WHERE event_type = 'login-failed' AND subject = ? AND date_time >= ?
            AND action NOT LIKE ?",
            [$username, $since, '%(' . self::TOO_MANY_ATTEMPTS . ')']
        );
    }

    /** The username goes in subject so recentFailedLogins() can count by it. */
    private function logFailedLogin(EventLogTable $trackTable, string $username, string $reason): void
    {
        $trackTable->addEventLog($username, 'login-failed', "Failed login for '{$username}' ({$reason})", 'login');
    }

    public function passwordHash($password)
    {
        if (empty($password)) {
            return null;
        }

        $options = [
            'cost' => 14
        ];

        return password_hash($password, PASSWORD_BCRYPT, $options);
    }

    /**
     * Only a Super Admin may change a Super Admin account or give anyone the
     * Super Admin role. Without this, anyone allowed to edit users could
     * promote themselves, demote a Super Admin, or reset a Super Admin's
     * password and sign in as them.
     *
     * @param int $targetUserId the account being changed, 0 for a new one
     * @param mixed $newRoleId the role being assigned, null when unchanged
     */
    private function mayManage(int $targetUserId, mixed $newRoleId): bool
    {
        if ((new Container('credo'))->roleCode === 'SA') {
            return true;
        }
        $saRoleIds = array_map('intval', $this->db->fetchFirstColumn("SELECT role_id FROM roles WHERE role_code = 'SA'"));
        if ($newRoleId !== null && in_array((int) $newRoleId, $saRoleIds, true)) {
            return false;
        }
        if ($targetUserId > 0 && $saRoleIds !== []) {
            $isSuperAdmin = $this->db->fetchOne(
                'SELECT 1 FROM user_role_map WHERE user_id = ? AND role_id IN (?)',
                [$targetUserId, $saRoleIds],
                [ParameterType::INTEGER, ArrayParameterType::INTEGER]
            );
            if ($isSuperAdmin !== false) {
                return false;
            }
        }
        return true;
    }

    public function addUserDetails($params, $configResult)
    {
        if (!$this->mayManage(0, $params['roleId'] ?? null)) {
            return 0;
        }
        $password = $this->passwordHash($params['password']);
        $lastInsertId = 0;
        if (isset($params['userName']) && trim($params['userName']) != "") {
            $data = array(
                'first_name' => $params['firstName'],
                'last_name' => $params['lastName'],
                'login' => $params['userName'],
                'password' => $password,
                'email' => $params['email'],
                'status' => $params['status'],
                'language' => $params['language'],
                'contact_no' => $params['mobile_no'],
                'created_on' => CommonService::getDateTime()
            );
            $this->db->insert('users', $data);
            $lastInsertId = (int) $this->db->lastInsertId();
            if ($lastInsertId > 0) {
                $this->db->insert('user_role_map', ['user_id' => $lastInsertId, 'role_id' => $params['roleId']]);
                $this->saveLocationsAndTokens($lastInsertId, $params);
            }
            $this->saveUserImage((int) $lastInsertId);

            return $lastInsertId;
        }
    }

    public function updateUserDetails($params, $configResult)
    {
        $userId = base64_decode($params['userId']);
        if (!$this->mayManage((int) $userId, $params['roleId'] ?? null)) {
            return 0;
        }
        if (isset($params['password']) && $params['password'] != '') {
            $password = $this->passwordHash($params['password']);
            $this->db->update('users', ['password' => $password], ['id' => $userId]);
        }
        if (isset($params['userName']) && trim($params['userName']) != "") {
            $data = array(
                'first_name' => $params['firstName'],
                'last_name' => $params['lastName'],
                'login' => $params['userName'],
                'email' => $params['email'],
                'contact_no' => $params['mobile_no'],
                'status' => $params['status'],
                'language' => $params['language']
            );
            $this->db->update('users', $data, ['id' => $userId]);
            if ($userId > 0) {
                $this->db->update('user_role_map', ['role_id' => $params['roleId']], ['user_id' => $userId]);
                $this->db->delete('user_location_map', ['user_id' => $userId]);
                $this->db->delete('user_token_map', ['user_id' => $userId]);
                $this->saveLocationsAndTokens((int) $userId, $params);
            }
            $this->clearUserImage((int) $userId, $params);

            $this->saveUserImage((int) $userId);

            return $userId;
        }
    }

    /** Saves the locations and tokens chosen on the add and edit screens. */
    private function saveLocationsAndTokens(int $userId, $params): void
    {
        $mappingType = $params['mappingType'] ?? '';
        if (in_array($mappingType, ['country', 'province', 'district'], true) && !empty($params[$mappingType])) {
            foreach ($params[$mappingType] as $location) {
                $this->db->insert('user_location_map', ['user_id' => $userId, 'location_id' => $location, 'mapping_type' => $mappingType]);
            }
        }

        if (isset($params['token']) && trim($params['token']) != '') {
            foreach (explode(',', $params['token']) as $token) {
                $this->db->insert('user_token_map', ['user_id' => $userId, 'token' => trim($token)]);
            }
        }
    }

    public function fetchAllUsers($parameters, $acl)
    {

        /* Array of database columns which should be read and sent back to DataTables. Use a space where
         * you want to insert a non-database field (for example a counter or static image)
         */

        $aColumns = array('first_name', 'last_name', 'email', 'status');
        $orderColumns = array('first_name', 'email', 'status');


        /*
         * SQL queries
         * Get data to display
         */
        // The search reads $aColumns and the sort $orderColumns, as the table shows them.
        [$search, $values] = DataTables::search($aColumns, $parameters);
        $where = $search !== '' ? " WHERE $search" : '';
        $order = DataTables::order($orderColumns, $parameters);

        $rResult = $this->db->fetchAllAssociative(
            "SELECT * FROM users$where" . ($order !== '' ? " ORDER BY $order" : '') . DataTables::limit($parameters),
            $values
        );
        $iFilteredTotal = (int) $this->db->fetchOne("SELECT COUNT(*) FROM users$where", $values);

        /* Total data set length */
        $iTotal = (int) $this->db->fetchOne('SELECT COUNT(*) FROM users');
        $output = array(
            "sEcho" => (int) $parameters['sEcho'],
            "iTotalRecords" => $iTotal,
            "iTotalDisplayRecords" => $iFilteredTotal,
            "aaData" => array()
        );

        $loginContainer = new Container('credo');
        $role = $loginContainer->roleCode;
        $update = (bool) $acl->isAllowed($role, 'Application\Controller\UsersController', 'edit');
        $updatePassword = (bool) $acl->isAllowed($role, 'Application\Controller\UsersController', 'reset-password');

        foreach ($rResult as $aRow) {
            $row = [];

            $row[] = CommonService::escapeHtml(ucwords($aRow['first_name'] . " " . $aRow['last_name']));
            $row[] = CommonService::escapeHtml($aRow['email']);
            $row[] = CommonService::escapeHtml(ucwords($aRow['status']));
            $actionStr = '';
            if ($update) {
                $editStr = '<a href="/users/edit/' . base64_encode($aRow['id']) . '" class="btn btn-info btn-xs" title="Edit"><i class="fa fa-pencil"></i> Edit</a>';
                $actionStr .= $editStr;
            }
            if ($updatePassword) {
                $resetPasswordStr = ' <a href="javascript:void(0);" onclick="showModal(\'/users/reset-password/' . base64_encode($aRow['id']) . '\',\'800\',\'450\');" class="btn btn-warning btn-xs" title="Reset Password">Reset Password</a>';
                $actionStr .= $resetPasswordStr;
            }
            if ($update || $updatePassword) {
                $row[] = $actionStr;
            }
            $output['aaData'][] = $row;
        }
        return $output;
    }

    public function fetchUser($id)
    {
        $user = $this->db->fetchAssociative(
            'SELECT u.*, urm.role_id FROM users u LEFT JOIN user_role_map urm ON urm.user_id = u.id WHERE u.id = ?',
            [$id]
        );
        if ($user === false) {
            return null;
        }
        $user['userToken'] = $this->db->fetchAllAssociative('SELECT token FROM user_token_map WHERE user_id = ? ORDER BY token ASC', [$id]);

        // The templates read the user as $result->name and as $result['name'].
        return new \ArrayObject($user, \ArrayObject::ARRAY_AS_PROPS);
    }

    public function logout($username)
    {
        $dbConnection = $this->db;
        $trackTable = new EventLogTable($dbConnection);
        $subject = '';
        $eventType = 'log-out';
        $action = $username . ' logged out';
        $resourceName = 'log-out';
        $trackTable->addEventLog($subject, $eventType, $action, $resourceName);
    }

    public function updateUserProfileDetails($params)
    {
        // The profile is the signed-in user's own, whatever id the form sends.
        $userId = (new Container('credo'))->userId;
        if (!empty($userId)) {
            $data = array(
                'first_name' => $params['firstName'],
                'last_name' => $params['lastName'],
                'email' => $params['email'],
                'contact_no' => $params['mobile_no']
            );
            $this->db->update('users', $data, ['id' => $userId]);
            $this->clearUserImage((int) $userId, $params);
            $this->saveUserImage((int) $userId);

            return $userId;
        }
    }

    /**
     * Clears the user's photo if the form's "Clear" was pressed. The form sends
     * the photo it showed as removedImage, so a newer photo stays.
     */
    private function clearUserImage(int $userId, $params): void
    {
        if (($params['existImage'] ?? null) === '') {
            $this->db->update('users', ['user_image' => ''], ['id' => $userId, 'user_image' => $params['removedImage'] ?? '']);
        }
    }

    /**
     * Saves the photo from the form's user_image field as the user's photo.
     * The photo is scaled down to fit 320 by 214 pixels.
     */
    private function saveUserImage(int $userId): void
    {
        if (empty($_FILES['user_image']['name'])) {
            return;
        }
        $folder = CommonService::buildSafePath(UPLOAD_PATH, ['users']);
        $fileName = $folder === false ? null : UploadedImage::save($_FILES['user_image'], $folder, $userId . '_' . CommonService::generateRandomString(16), 320, 214);
        if ($fileName !== null) {
            $this->db->update('users', ['user_image' => '/uploads/users/' . $fileName], ['id' => $userId]);
        }
    }

    /**
     * The address of the user's photo, or '' if there is none. Inside a
     * transaction it locks the user's row, so a second save waits for the first.
     */
    public function userImage(int $userId): string
    {
        return (string) $this->db->fetchOne('SELECT user_image FROM users WHERE id = ? FOR UPDATE', [$userId]);
    }

    /**
     * Deletes the user's last photo after a save that cleared or replaced it.
     * Call this after the commit, because a deleted file cannot be rolled back.
     */
    public function finishImageChange(int $userId, string $lastImage): void
    {
        $image = $this->userImage($userId);
        if ($image === $lastImage) {
            return;
        }
        // The page header shows the signed-in user's photo from the session.
        $loginContainer = new Container('credo');
        if ((int) $loginContainer->userId === $userId) {
            $loginContainer->userImage = $image;
        }
        $file = UPLOAD_PATH . DIRECTORY_SEPARATOR . 'users' . DIRECTORY_SEPARATOR . basename($lastImage);
        if (
            $lastImage === '/uploads/users/' . basename($lastImage)
            && is_file($file)
            && $this->db->fetchOne('SELECT 1 FROM users WHERE user_image = ?', [$lastImage]) === false
        ) {
            unlink($file);
        }
    }

    /**
     * Saves the signed-in user's new password. The current password must be
     * right, and the new one must match its confirmation. Returns 0 when
     * either check fails.
     */
    public function updatePassword($params)
    {
        $newPassword = (string) ($params['newpassword'] ?? '');
        if (!$this->checkPassword($params) || trim($newPassword) === '' || $newPassword !== (string) ($params['confirmpassword'] ?? '')) {
            return 0;
        }
        $loginContainer = new Container('credo');
        $userId = $loginContainer->userId;
        $password = $this->passwordHash($newPassword);
        $data = array('password' => $password);
        return $this->db->update('users', $data, ['id' => $userId]);
    }

    public function checkPassword($params)
    {
        $hash = $this->db->fetchOne('SELECT password FROM users WHERE id = ?', [(new Container('credo'))->userId]);

        return is_string($hash) && password_verify((string) ($params['password'] ?? ''), $hash);
    }

    public function resetPassword($params)
    {
        $userId = base64_decode($params->userId);
        if (!$this->mayManage((int) $userId, null)) {
            return 0;
        }
        $password = $this->passwordHash($params['newPassword']);
        $data = array('password' => $password);
        return $this->db->update('users', $data, ['id' => $userId]);
    }

    /** The users whose login or email is $user. Used by bin/console reset-password. */
    public function findByLoginOrEmail(string $user): array
    {
        return $this->db->fetchAllAssociative('SELECT id, login, email FROM users WHERE login = ? OR email = ?', [$user, $user]);
    }

    public function setPasswordHash(int $userId, string $hash): int
    {
        return $this->db->update('users', ['password' => $hash], ['id' => $userId]);
    }

    /**
     * The scope of an active user who is not signed in, such as the
     * requester of a queued bulk download. Null when the user is missing or
     * inactive, so the caller can refuse rather than fall back to all access.
     *
     * @return array{roleCode: string, token: list<string>, userMappedIds: ?list<string>, userMappingType: ?string}|null
     */
    public function scopeOf(int $userId): ?array
    {
        $roleCode = $this->db->fetchOne(
            "SELECT r.role_code
            FROM users u
            JOIN user_role_map urm ON urm.user_id = u.id
            JOIN roles r ON r.role_id = urm.role_id
            WHERE u.id = ? AND u.status = 'active'",
            [$userId]
        );
        if ($roleCode === false) {
            return null;
        }
        return ['roleCode' => (string) $roleCode] + $this->scopeFor($userId, (string) $roleCode);
    }

    /**
     * The token and location limits the login puts in the session.
     *
     * @return array{token: list<string>, userMappedIds: ?list<string>, userMappingType: ?string}
     */
    private function scopeFor(int $userId, string $roleCode): array
    {
        // A Super Admin has all access: no location mapping and no token
        // restriction, whatever is assigned on the user screen. That is also
        // who sees the audits whose location cannot be resolved, to fix them.
        if ($roleCode === 'SA') {
            return ['token' => [], 'userMappedIds' => null, 'userMappingType' => null];
        }
        $userMappedIdsArray = null;
        $userMappingType = null;
        foreach ((new UserLocationMapTable($this->db))->fetchSelectedLocation($userId) as $ulMap) {
            $userMappedIdsArray[] = $ulMap['location_id'];
            $userMappingType = $ulMap['mapping_type'];
        }

        $token = $this->db->fetchFirstColumn('SELECT token FROM user_token_map WHERE user_id = ? ORDER BY token ASC', [$userId]);

        return ['token' => $token, 'userMappedIds' => $userMappedIdsArray, 'userMappingType' => $userMappingType];
    }

    public function userEventLog($sResult)
    {
        $dbConnection = $this->db;
        $gTable = new GlobalTable($dbConnection);
        $trackTable = new EventLogTable($dbConnection);
        // A new session ID at login, so an ID planted in the browser before
        // login (session fixation) is not the one that becomes signed in.
        // true deletes the old session's data on the server.
        if (session_status() === PHP_SESSION_ACTIVE) {
            session_regenerate_id(true);
        }
        $loginContainer = new Container('credo');
        $scope = $this->scopeFor((int) $sResult['id'], (string) $sResult['role_code']);

        $language = $gTable->getGlobalValue('language');
        if (isset($sResult['language']) && !empty($sResult['language'])) {
            $loginContainer->language = $sResult['language'];
        } elseif (!empty($language)) {
            $loginContainer->language = $language;
        } else {
            $loginContainer->language = 'en_US';
        }
        $loginContainer->userId = $sResult['id'];
        $loginContainer->login = $sResult['login'];
        $loginContainer->roleCode = $sResult['role_code'];
        $loginContainer->roleId = $sResult['role_id'];
        $loginContainer->token = $scope['token'];
        $loginContainer->userMappedIds = $scope['userMappedIds'];
        $loginContainer->userMappingType = $scope['userMappingType'];
        $loginContainer->userImage = $sResult['user_image'];
        $subject = '';
        $eventType = 'login in';
        $action = $sResult['login'] . ' logged in';
        $resourceName = 'login in';
        $trackTable->addEventLog($subject, $eventType, $action, $resourceName);

        $redirect = $gTable->getGlobalValue('web_version');
        $redirectRoute = 'dashboard';
        if (isset($redirect) && !empty($redirect) && !is_array($redirect)) {
            if (!empty($redirect) && $redirect == 'v6') {
                $redirectRoute = 'dashboard-v6';
            }
            if (!empty($redirect) && $redirect == 'v3') {
                $redirectRoute = 'dashboard';
            }
        }
        return $redirectRoute;
    }
}
