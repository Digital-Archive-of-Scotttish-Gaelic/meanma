<?php

namespace models;

class users
{
  public static function getUser($email) {
    $db = new database();
    $dbh = $db->getDatabaseHandle();
    try {
      $sth = $dbh->prepare("SELECT `password`, `salt`, `firstname`, `lastname`, `slip_admin`, 
        `passwordAuth`, `isActive`, `superuser`, `must_change_password`, `auth_version`, UNIX_TIMESTAMP(`last_logged_in`) AS last_logged_in,
				UNIX_TIMESTAMP(`updated`) AS updated FROM user WHERE email = :email;");
      $sth->execute(array(":email"=>$email));
      $row = $sth->fetch();
	      if (!$row) {
	        return null;
	      }
      $user = new user($email);
      $user->setPassword($row['password']);
      $user->setSalt($row['salt']);
      $user->setFirstName($row['firstname']);
      $user->setLastName($row['lastname']);
      $user->setIsSlipAdmin($row['slip_admin']);
      $user->setPasswordAuth($row['passwordAuth']);
	      $user->setIsActive($row['isActive']);
      $user->setUserFlag($row["superuser"]);
      $user->setMustChangePassword($row["must_change_password"]);
      $user->setAuthVersion($row["auth_version"]);
      $user->setUpdated($row["updated"]);
      self::_setGroups($user);  //set the user's groups
      return $user;
    } catch (PDOException $e) {
      echo $e->getMessage();
    }
  }

	/**
	 * Fetches a list of a user's groups from the DB and sets them in the user's instance
	 * @param $user
	 * @return user
	 */
  private static function _setGroups($user) {
  	$db = new database();
  	$dbh = $db->getDatabaseHandle();
	  $sql = <<<SQL
			SELECT id, name, theme, lastUsed
				FROM userGroup ug
				JOIN userGroupMembers ugm ON ugm.groupId = ug.id  
				 WHERE ugm.userEmail = :email
				 ORDER BY lastUsed DESC
SQL;

	  try {
		  $sth = $dbh->prepare($sql);
		  $sth->execute(array(":email"=>$user->getEmail()));
		  $i = 0;
		  while ($row = $sth->fetch()) {
		  	$group = new usergroup($row["id"], $row["name"], $row["theme"], $row["lastUsed"]);
			  $user->addGroup($group);
			  if ($i == 0) {  //the most recently used group will always be the first item due to ORDER BY lastUsed DESC
			  	$user->setLastUsedGroup($group);
			  }
			  $i++;
		  }
		  return $user;
	  } catch (PDOException $e) {
		  echo $e->getMessage();
	  }
  }

  public static function updateGroupLastUsed($groupId) {
	  $db = new database();
	  $dbh = $db->getDatabaseHandle();
	  $sql = <<<SQL
			UPDATE userGroupMembers 
				SET lastUsed = now()
				WHERE groupId = :groupId AND userEmail = :userEmail
SQL;
	  try {
		  $sth = $dbh->prepare($sql);
		  $sth->execute(array(":groupId"=>$groupId, ":userEmail"=>$_SESSION["user"]));
	  } catch (PDOException $e) {
		  echo $e->getMessage();
	  }
  }

  public static function saveUser($user) {
    $db = new database();
    $dbh = $db->getDatabaseHandle();
    try {
      $sth = $dbh->prepare("REPLACE INTO user(email, password, salt, firstname, lastname, slip_admin, passwordAuth, superuser, last_logged_in) VALUES 
				(:email, :password, :salt, :firstname, :lastname, :slip_admin, :passwordAuth, :superuser, now())");
      $sth->execute(array(":email"=>$user->getEmail(),
        ":password"=>$user->getPassword(), ":salt"=>$user->getSalt(), ":firstname"=>$user->getFirstName(),
        ":lastname"=>$user->getLastName(), ":slip_admin"=>$user->getIsSlipAdmin(),
        ":superuser"=>$user->getUserFlag(), ":passwordAuth"=>$user->getPasswordAuth()));
    } catch (PDOException $e) {
      echo $e->getMessage();
    }
  }

  public static function getAllUsers($isActive = 1) {
    $users = array();
    $db = new database();
    $dbh = $db->getDatabaseHandle();
    try {
      $sth = $dbh->prepare("SELECT email, firstname FROM user WHERE isActive = :isActive ORDER BY firstname ASC;");
      $sth->execute([":isActive"=>$isActive]);
      while ($row = $sth->fetch()) {
        $users[] = self::getUser($row["email"]);
      }
      return $users;
    } catch (PDOException $e) {
      echo $e->getMessage();
    }
  }

  public static function getAllAccounts(): array {
    $db = new database();
    $sth = $db->getDatabaseHandle()->query("SELECT email FROM user ORDER BY lastname, firstname, email");
    $accounts = [];
    while ($row = $sth->fetch()) {
      $account = self::getUser($row['email']);
      if ($account) {
        $accounts[] = $account;
      }
    }
    return $accounts;
  }

  public static function getAllGroups(): array {
    $db = new database();
    $groups = [];
    foreach ($db->getDatabaseHandle()->query("SELECT id,name,theme FROM userGroup ORDER BY name,id") as $row) {
      $groups[] = new usergroup($row['id'], $row['name'], $row['theme'], null);
    }
    return $groups;
  }

  public static function getAllSuperusers() {
	  $users = array();
	  $db = new database();
	  $dbh = $db->getDatabaseHandle();
	  try {
		  $sth = $dbh->prepare("SELECT email FROM user WHERE superuser = 1 ;");
		  $sth->execute();
		  while ($row = $sth->fetch()) {
			  $users[] = self::getUser($row["email"]);
		  }
		  return $users;
	  } catch (PDOException $e) {
		  echo $e->getMessage();
	  }
  }

  public static function checkSuperuserAuth() {
    $user = self::getUser($_SESSION["user"] ?? '');
    return $user && $user->getIsActive() && $user->getSuperuser();
  }

  public static function canEditCorpus(): bool {
    $user = self::getUser($_SESSION['user'] ?? '');
    return $user && $user->getIsActive() && ($user->getEditor() || $user->getSuperuser());
  }

  public static function isAuthenticated(): bool {
    if (empty($_SESSION["user"]) || empty($_SESSION["loginTime"])) {
      return false;
    }

    if (time() - (int) $_SESSION["loginTime"] > (60 * 60 * 10)) {
      self::clearAuthenticationSession();
      return false;
    }

    $user = self::getUser($_SESSION["user"]);
    if (!$user || !$user->getIsActive()
        || !isset($_SESSION['authVersion'])
        || (int) $_SESSION['authVersion'] !== $user->getAuthVersion()) {
      self::clearAuthenticationSession();
      return false;
    }

    $_SESSION['mustChangePassword'] = $user->getMustChangePassword();

    return true;
  }

  public static function clearAuthenticationSession(): void {
    unset(
      $_SESSION["loginTime"],
      $_SESSION["user"],
      $_SESSION["email"],
      $_SESSION["groupId"],
      $_SESSION['authVersion'],
      $_SESSION['mustChangePassword'],
      $_SESSION['adminReauthenticatedAt'],
      $_SESSION['adminReauthenticatedUser'],
      $_SESSION['postPasswordChangeDestination']
    );
  }

  public static function verifyPasswordAndMigrate(user $user, string $password): bool {
    if (!$user->getIsActive()) {
      passwordhasher::consumeVerificationTime($password);
      return false;
    }

    if (!$user->checkPassword($password)) {
      if (!passwordhasher::isModernHash($user->getPassword())) {
        passwordhasher::consumeVerificationTime($password);
      }
      return false;
    }

    try {
      if (passwordhasher::needsRehash($user->getPassword(), $user->getStoredSalt())) {
        self::rehashPasswordIfCurrent($user, $password);
      }
    } catch (\Throwable $exception) {
      error_log('MEANMA password rehash failed for an authenticated account: ' . $exception->getMessage());
    }

    return true;
  }

  public static function rehashPasswordIfCurrent(user $user, string $password): bool {
    if (!$user->getIsActive() || !$user->checkPassword($password)) {
      return false;
    }

    $newHash = passwordhasher::hash($password);
    $db = new database();
    $dbh = $db->getDatabaseHandle();
    $sth = $dbh->prepare(
      "UPDATE user SET password = :newPassword, salt = ''
       WHERE email = :email AND password = :oldPassword AND salt = :oldSalt AND isActive = 1"
    );
    $sth->execute([
      ':newPassword' => $newHash,
      ':email' => $user->getEmail(),
      ':oldPassword' => $user->getPassword(),
      ':oldSalt' => $user->getStoredSalt(),
    ]);

    return $sth->rowCount() === 1;
  }

  public static function setPasswordRecoveryAuthorization(string $email, string $authorization): void {
    $db = new database();
    $db->exec(
      "UPDATE user SET passwordAuth = :authorization WHERE email = :email AND isActive = 1",
      [":authorization" => $authorization, ":email" => $email]
    );
  }

  public static function replacePasswordWithAuthorization(
    string $email,
    string $password,
    string $salt,
    string $authorization
  ): bool {
    $db = new database();
    $dbh = $db->getDatabaseHandle();
    $sth = $dbh->prepare(
      "UPDATE user SET password = :password, salt = :salt, passwordAuth = NULL,
       must_change_password = 0, auth_version = auth_version + 1
       WHERE email = :email AND passwordAuth = :authorization AND isActive = 1"
    );
    $sth->execute([
      ":password" => $password,
      ":salt" => $salt,
      ":email" => $email,
      ":authorization" => $authorization,
    ]);

    return $sth->rowCount() === 1;
  }

  public static function completeRequiredPassword(string $email, string $password, int $authVersion): ?int {
    $db = new database();
    $pdo = $db->getDatabaseHandle();
    $pdo->beginTransaction();
    try {
      $sth = $pdo->prepare(
        "UPDATE user SET password = :password, salt = '', must_change_password = 0,
         passwordAuth = NULL, auth_version = auth_version + 1
         WHERE email = :email AND isActive = 1 AND must_change_password = 1 AND auth_version = :authVersion"
      );
      $sth->execute([':password' => $password, ':email' => $email, ':authVersion' => $authVersion]);
      if ($sth->rowCount() !== 1) {
        $pdo->rollBack();
        return null;
      }
      securityaudit::record($email, $email, 'mandatory_password_change_completed', 'success', [], $pdo);
      $pdo->commit();
      return $authVersion + 1;
    } catch (\Throwable $exception) {
      if ($pdo->inTransaction()) { $pdo->rollBack(); }
      throw $exception;
    }
  }
}
