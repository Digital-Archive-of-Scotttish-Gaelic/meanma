<?php

namespace models;

use PDO;

class database {

  private $_dbh, $_sth, $_queryCount;
  private bool $transactional = false;

  /**
   * Creates and initialises a new Database object
   */
  public function __construct($dbName = null, private bool $throwErrors = false) {
    $this->_queryCount = 0;
    $dbName = $dbName ?? (getenv('MEANMA_DB_NAME') ?: DB);
    $dbHost = getenv('MEANMA_DB_HOST') ?: DB_HOST;
    $dbUser = getenv('MEANMA_DB_USER') ?: DB_USER;
    $dbPassword = getenv('MEANMA_DB_PASSWORD');
    $dbPassword = $dbPassword === false ? DB_PASSWORD : $dbPassword;
    $this->_dbh = new \PDO(
      "mysql:host=" . $dbHost . ";dbname=" . $dbName . ";charset=utf8;", $dbUser, $dbPassword, array(
        \PDO::MYSQL_ATTR_LOCAL_INFILE => true,
      ));
    $this->_dbh->setAttribute(\PDO::ATTR_ERRMODE, \PDO::ERRMODE_EXCEPTION);
  }

  public function getDatabaseHandle() {
    return $this->_dbh;
  }

  public function transaction(callable $operation) {
    $ownsTransaction = !$this->_dbh->inTransaction();
    $previous = $this->transactional;
    if ($ownsTransaction) {
      $this->_dbh->beginTransaction();
    }
    $this->transactional = true;
    try {
      $result = $operation();
      if ($ownsTransaction) {
        $this->_dbh->commit();
      }
      return $result;
    } catch (\Throwable $error) {
      if ($ownsTransaction && $this->_dbh->inTransaction()) {
        $this->_dbh->rollBack();
      }
      throw $error;
    } finally {
      $this->transactional = $previous;
    }
  }

  public function __destruct() {
    $this->_dbh = null;
    $this->_sth = null;
  }

  /**
   * A simple fetch function to run a prepared query
   *
   * @param string $sql      : The SQL for the query
   * @param array $values    : The params for the query (defaults to empty)
   * @return array $results  : The results array
   */
  public function fetch($sql, array $values = array()) {
    try {
	    $this->_queryCount++;
      $this->_sth = $this->_dbh->prepare($sql);
      $this->_sth->execute($values);
      $results = $this->_sth->fetchAll();
      return $results;
    } catch (PDOException $e) {
      if ($this->throwErrors || $this->transactional || $this->_dbh->inTransaction()) {
        throw $e;
      }
      echo $e->getMessage();
    }
  }

    public function fetchAssoc($sql, array $values = array()) {
        try {
            $this->_queryCount++;
            $this->_sth = $this->_dbh->prepare($sql);
            $this->_sth->execute($values);
            $results = $this->_sth->fetchAll(PDO::FETCH_ASSOC);
            return $results;
        } catch (PDOException $e) {
            if ($this->throwErrors || $this->transactional || $this->_dbh->inTransaction()) {
                throw $e;
            }
            echo $e->getMessage();
        }
    }

  /**
   * A simple execute function to run a prepared query
   *
   * @param string $sql      : The SQL for the query
   * @param array $values    : The params for the query (defaults to empty)
   */
  public function exec($sql, array $values = array()) {
    try {
    	$this->_queryCount++;
      $this->_sth = $this->_dbh->prepare($sql);
      $this->_sth->execute($values);
    } catch (PDOException $e) {
      if ($this->throwErrors || $this->transactional || $this->_dbh->inTransaction()) {
        throw $e;
      }
      echo $e->getMessage();
    }
  }

  public function getLastInsertId() {
    return $this->_dbh->lastInsertId();
  }

  public function getQueryCount() {
  	return $this->_queryCount;
  }
}
