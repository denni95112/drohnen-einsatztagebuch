<?php
namespace App\Utils;

use PDO;
use PDOException;

/**
 * Database connection wrapper
 */
class Database {
    private static $instance = null;
    private $db;
    
    private function __construct() {
        $configPath = dirname(__DIR__, 2) . '/config/config.php';
        
        if (file_exists($configPath)) {
            $config = require $configPath;
            $databasePath = $config['database_path'] ?? 'einsatzbuch.db';
        } else {
            $databasePath = 'einsatzbuch.db';
        }
        
        // Handle absolute paths
        if (!is_absolute_path($databasePath)) {
            $databasePath = dirname(__DIR__, 2) . '/' . $databasePath;
        }
        
        $dbDir = dirname($databasePath);
        if ($dbDir !== '.' && $dbDir !== '' && !is_dir($dbDir)) {
            mkdir($dbDir, 0755, true);
        }
        
        try {
            $this->db = new PDO('sqlite:' . $databasePath);
            $this->db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
            $this->initializeSchema();
        } catch (PDOException $e) {
            die("Datenbankfehler: Konnte keine Verbindung zur Datenbank herstellen. " . $e->getMessage());
        }
    }
    
    public static function getInstance() {
        if (self::$instance === null) {
            self::$instance = new self();
        }
        return self::$instance;
    }
    
    public function getConnection() {
        return $this->db;
    }
    
    private function getColumns(string $table): array {
        return array_column($this->db->query("PRAGMA table_info({$table})")->fetchAll(PDO::FETCH_ASSOC), 'name');
    }
    
    private function addColumnIfMissing(string $table, string $column, string $definition): void {
        if (!in_array($column, $this->getColumns($table), true)) {
            try {
                $this->db->exec("ALTER TABLE {$table} ADD COLUMN {$column} {$definition}");
            } catch (PDOException $e) {
                // Right after an update another request may have added it in the meantime
                if (!in_array($column, $this->getColumns($table), true)) {
                    throw $e;
                }
            }
        }
    }
    
    private function dropIfColumnMissing(string $table, string $column): void {
        $columns = $this->getColumns($table);
        if ($columns !== [] && !in_array($column, $columns, true)) {
            $this->db->exec("DROP TABLE {$table}");
        }
    }
    
    private function initializeSchema() {
        $this->db->exec("CREATE TABLE IF NOT EXISTS personal (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            vorname TEXT,
            nachname TEXT,
            dashboard_id INTEGER
        )");
        
        $this->db->exec("CREATE TABLE IF NOT EXISTS einsatz (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            einsatznummer TEXT,
            adresse TEXT,
            gps_lat TEXT,
            gps_lng TEXT,
            einsatzart TEXT,
            gruppenfuehrer_id INTEGER,
            dokumentierende_id INTEGER,
            startzeit DATETIME,
            endzeit DATETIME DEFAULT NULL
        )");
        
        $this->addColumnIfMissing('einsatz', 'uavbos_mission_id', 'TEXT DEFAULT NULL');
        // Per operation: show the live map on the page of the log, use a weather station
        $this->addColumnIfMissing('einsatz', 'weather_station_id', 'TEXT DEFAULT NULL');
        // Show the streams also to viewers of the monitor link without login
        $this->addColumnIfMissing('einsatz', 'streams_shared', 'INTEGER NOT NULL DEFAULT 0');
        // Elements of the situation monitor as JSON, see MonitorService
        $this->addColumnIfMissing('einsatz', 'monitor_items', 'TEXT DEFAULT NULL');
        
        $this->db->exec("CREATE TABLE IF NOT EXISTS einsatz_personal (
            einsatz_id INTEGER,
            personal_id INTEGER
        )");
        
        $this->db->exec("CREATE TABLE IF NOT EXISTS einsatz_dokumentation (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            einsatz_id INTEGER,
            zeilennummer INTEGER,
            zeitpunkt DATETIME,
            text TEXT
        )");
        
        $this->db->exec("CREATE TABLE IF NOT EXISTS drohnen (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            name TEXT NOT NULL
        )");
        
        $this->addColumnIfMissing('drohnen', 'uavbos_device_id', 'TEXT DEFAULT NULL');
        
        $this->db->exec("CREATE TABLE IF NOT EXISTS uavbos_height_state (
            einsatz_id INTEGER NOT NULL,
            device_id TEXT NOT NULL,
            last_height_m REAL NOT NULL,
            last_recorded_at TEXT NOT NULL,
            PRIMARY KEY (einsatz_id, device_id)
        )");
        
        $this->db->exec("CREATE TABLE IF NOT EXISTS streams (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            einsatz_id INTEGER DEFAULT NULL,
            name TEXT NOT NULL,
            url TEXT NOT NULL
        )");
        
        // Reports of "Drohnen Flugzeit Kalkulation" about flying drones, see FlightTimeService
        $this->db->exec("CREATE TABLE IF NOT EXISTS flight_time_state (
            device_id TEXT PRIMARY KEY,
            name TEXT NOT NULL,
            level TEXT NOT NULL,
            title TEXT NOT NULL,
            text TEXT NOT NULL
        )");
        // When it was reported the last time
        $this->addColumnIfMissing('flight_time_state', 'reported_at', 'INTEGER NOT NULL DEFAULT 0');
        $this->db->exec("CREATE TABLE IF NOT EXISTS flight_time_report (
            id INTEGER PRIMARY KEY,
            valid_until INTEGER NOT NULL,
            unseen INTEGER NOT NULL
        )");
        
        // Its log entries, so that none is written twice
        $this->db->exec("CREATE TABLE IF NOT EXISTS flight_time_entry (
            entry_key TEXT PRIMARY KEY,
            created_at INTEGER NOT NULL
        )");
        
        // Answers of UAV-BOS, shared by all viewers
        $this->db->exec("CREATE TABLE IF NOT EXISTS uavbos_cache (
            cache_key TEXT PRIMARY KEY,
            value TEXT DEFAULT NULL,
            fetched_at INTEGER NOT NULL
        )");
        
        // Development versions created these tables with other columns. They only hold
        // logins, so replace them; everyone has to log in once more.
        $this->dropIfColumnMissing('auth_tokens', 'fingerprint');
        $this->dropIfColumnMissing('login_attempts', 'ip_address');
        
        $this->db->exec("CREATE TABLE IF NOT EXISTS auth_tokens (
            token_hash TEXT PRIMARY KEY,
            is_admin INTEGER NOT NULL DEFAULT 0,
            fingerprint TEXT NOT NULL,
            expires_at INTEGER NOT NULL
        )");
        
        $this->db->exec("CREATE TABLE IF NOT EXISTS login_attempts (
            ip_address TEXT NOT NULL,
            attempted_at INTEGER NOT NULL
        )");
        
        // Create indexes
        $this->db->exec("CREATE INDEX IF NOT EXISTS idx_einsatz_personal_einsatz_id ON einsatz_personal(einsatz_id)");
        $this->db->exec("CREATE INDEX IF NOT EXISTS idx_einsatz_personal_personal_id ON einsatz_personal(personal_id)");
        $this->db->exec("CREATE INDEX IF NOT EXISTS idx_einsatz_dokumentation_einsatz_id ON einsatz_dokumentation(einsatz_id)");
        $this->db->exec("CREATE INDEX IF NOT EXISTS idx_einsatz_dokumentation_einsatz_zeile ON einsatz_dokumentation(einsatz_id, zeilennummer)");
        $this->db->exec("CREATE INDEX IF NOT EXISTS idx_einsatz_startzeit ON einsatz(startzeit)");
        $this->db->exec("CREATE INDEX IF NOT EXISTS idx_personal_dashboard_id ON personal(dashboard_id)");
    }
}

/**
 * Helper function for absolute path check
 */
function is_absolute_path($path) {
    if (empty($path)) {
        return false;
    }
    return (PHP_OS_FAMILY === 'Windows' && (preg_match('/^[A-Z]:[\\\\\/]/i', $path) || preg_match('/^\\\\/', $path))) 
        || (PHP_OS_FAMILY !== 'Windows' && $path[0] === '/');
}
