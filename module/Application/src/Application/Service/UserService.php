<?php

namespace Application\Service;

use Application\Session\Container;
use Doctrine\DBAL\Connection;

class UserService
{

    public $sm = null;
    public \Application\Model\UsersTable $usersTable;

    public function __construct($sm, $usersTable)
    {
        $this->sm = $sm;
        $this->usersTable = $usersTable;
    }

    public function login($params)
    {
        $configResult = $this->sm->get('Config');
        return $this->usersTable->login($params, $configResult);
    }

    public function addUser($params)
    {
        $db = $this->sm->get(Connection::class);
        $db->beginTransaction();
        try {
            $configResult = $this->sm->get('Config');
            $result = $this->usersTable->addUserDetails($params, $configResult);
            if ($result > 0) {
                $db->commit();
                //<-- Event log
                $subject = $result;
                $eventType = 'user-add';
                $action = 'added a new user ' . $params['userName'];
                $resourceName = 'users';
                $eventLogDb = $this->sm->get('EventLogTable');
                $eventLogDb->addEventLog($subject, $eventType, $action, $resourceName);
                //-------->
                $container = new Container('alert');
                $container->alertMsg = 'User added successfully';
            } else {
                $db->rollBack();
            }
        } catch (\Exception $exc) {
            if ($db->isTransactionActive()) {
                $db->rollBack();
            }
            error_log($exc->getMessage());
            error_log($exc->getTraceAsString());
        }
    }

    public function updateUser($params)
    {
        $db = $this->sm->get(Connection::class);
        $configResult = $this->sm->get('Config');
        $db->beginTransaction();
        try {
            $userId = (int) base64_decode($params['userId']);
            $lastImage = $this->usersTable->userImage($userId);
            $result = $this->usersTable->updateUserDetails($params, $configResult);
            if ($result > 0) {
                $db->commit();
                $this->usersTable->finishImageChange($userId, $lastImage);
                //<-- Event log
                $subject = $result;
                $eventType = 'user-update';
                $action = 'updates a user ' . $params['userName'];
                $resourceName = 'users';
                $eventLogDb = $this->sm->get('EventLogTable');
                $eventLogDb->addEventLog($subject, $eventType, $action, $resourceName);
                //-------->
                $container = new Container('alert');
                $container->alertMsg = 'User details updated successfully';
            } else {
                $db->rollBack();
            }
        } catch (\Exception $exc) {
            if ($db->isTransactionActive()) {
                $db->rollBack();
            }
            error_log($exc->getMessage());
            error_log($exc->getTraceAsString());
        }
    }

    public function getAllUsers($parameters)
    {

        $acl = $this->sm->get('AppAcl');
        return $this->usersTable->fetchAllUsers($parameters, $acl);
    }

    public function getUser($id)
    {
        return $this->usersTable->fetchUser($id);
    }

    public function logout($params)
    {
        return $this->usersTable->logout($params);
    }

    public function updateUserProfile($params)
    {
        $db = $this->sm->get(Connection::class);
        $db->beginTransaction();
        try {
            $userId = (int) (new Container('credo'))->userId;
            $lastImage = $this->usersTable->userImage($userId);
            $result = $this->usersTable->updateUserProfileDetails($params);
            if ($result > 0) {
                $db->commit();
                $this->usersTable->finishImageChange($userId, $lastImage);
                //<-- Event log
                $subject = $result;
                $eventType = 'user-profile-update';
                $action = 'updates a user profile' . $params['userName'];
                $resourceName = 'users';
                $eventLogDb = $this->sm->get('EventLogTable');
                $eventLogDb->addEventLog($subject, $eventType, $action, $resourceName);
                //-------->
                $container = new Container('alert');
                $container->alertMsg = 'User Profile details updated successfully';
            } else {
                $db->rollBack();
            }
        } catch (\Exception $exc) {
            if ($db->isTransactionActive()) {
                $db->rollBack();
            }
            error_log($exc->getMessage());
            error_log($exc->getTraceAsString());
        }
    }

    public function checkPassword($params)
    {
        try {
            $result = $this->usersTable->checkPassword($params);
            if ($result === true) {
                return 1;
            } else {
                return 0;
            }
        } catch (\Exception $exc) {
            error_log($exc->getMessage());
            error_log($exc->getTraceAsString());
        }
    }

    public function updatePassword($params)
    {
        $db = $this->sm->get(Connection::class);
        $db->beginTransaction();
        try {
            $result = $this->usersTable->updatePassword($params);
            if ($result > 0) {
                $db->commit();
                //<-- Event log
                $subject = $result;
                $eventType = 'user-password-update';
                $action = 'updates a user password' . $params['userName'];
                $resourceName = 'users';
                $eventLogDb = $this->sm->get('EventLogTable');
                $eventLogDb->addEventLog($subject, $eventType, $action, $resourceName);
                //-------->
                $container = new Container('alert');
                $container->alertMsg = 'Password changed successfully';
            } else {
                $db->rollBack();
                $container = new Container('alert');
                $container->alertMsg = $this->sm->get('translator')->translate('Password not changed. Check the old password, and that the new password matches its confirmation.');
            }
        } catch (\Exception $exc) {
            if ($db->isTransactionActive()) {
                $db->rollBack();
            }
            error_log($exc->getMessage());
            error_log($exc->getTraceAsString());
        }
    }

    public function resetPassword($params)
    {
        $db = $this->sm->get(Connection::class);
        $db->beginTransaction();
        try {
            $result = $this->usersTable->resetPassword($params);
            if ($result > 0) {
                $db->commit();
                //<-- Event log
                $subject = $result;
                $eventType = 'user-password-reset';
                $action = 'resets a user password' . $params['userfirstName'];
                $resourceName = 'users';
                $eventLogDb = $this->sm->get('EventLogTable');
                $eventLogDb->addEventLog($subject, $eventType, $action, $resourceName);
                //-------->
                //$container = new Container('alert');
                //$container->alertMsg = 'Password changed successfully';
            } else {
                $db->rollBack();
            }
        } catch (\Exception $exc) {
            if ($db->isTransactionActive()) {
                $db->rollBack();
            }
            error_log($exc->getMessage());
            error_log($exc->getTraceAsString());
        }
    }
    
}
