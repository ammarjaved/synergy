<?php
/*
 * Database connection settings.
 * Copy this file to services/connection.php on each machine and fill in that machine's details.
 * services/connection.php is listed in .gitignore, so each server keeps its own copy.
 */
class Connection
{
    public $hostname = 'localhost';
    public $database = 'gis';
    public $username = 'postgres';
    public $password = 'CHANGE_ME';
    public $port     = '5432';
    public $conDB;

    public function connectionDB()
    {
        $this->conDB = pg_connect("host=$this->hostname dbname=$this->database user=$this->username password=$this->password port=$this->port");
        if (!$this->conDB) {
            die("connection failed");
        }
    }

    public function closeConnection()
    {
        pg_close($this->conDB);
    }
}

$con = new Connection();
echo $con->connectionDB();
