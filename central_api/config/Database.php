<?php
// This file contains the database connection logic using PDO.

class Database {
    // These properties hold the database connection details.
    // They are read from the config.php file.
    private $host = DB_HOST;
    private $db_name = DB_NAME;
    private $username = DB_USER;
    private $password = DB_PASS;
    private $conn;

    public function __construct(?string $dbName = null) {
        if ($dbName !== null && trim($dbName) !== '') {
            $this->db_name = trim($dbName);
        }
    }

    /**
     * Creates and returns a database connection object (PDO).
     * This method uses the Singleton pattern to ensure only one connection is made.
     * @return PDO The database connection object.
     */
    public function getConnection() {
        // If a connection already exists, return it to prevent re-connecting.
        if ($this->conn) {
            return $this->conn;
        }

        // DSN (Data Source Name) for the database connection.
        $dsn = 'mysql:host=' . $this->host . ';dbname=' . $this->db_name . ';charset=utf8mb4';

        try {
            // Create a new PDO instance.
            $this->conn = new PDO($dsn, $this->username, $this->password);
            
            // Set PDO attributes for error handling and fetch mode.
            $this->conn->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
            $this->conn->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
            
        } catch(PDOException $e) {
            // In a production environment, this error should be logged to a file.
            // For development, we can display the error.
            echo 'Connection Error: ' . $e->getMessage();
            exit(); // Stop the script if connection fails.
        }

        return $this->conn;
    }
}
