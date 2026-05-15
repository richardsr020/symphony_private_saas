<?php
/**
 * Configuration globale de Symphony
 * Tous les paramètres de l'application sont centralisés ici
 */

// Empêcher l'accès direct
if (!defined('SYMPHONY_ACCESS')) {
    die('Accès direct interdit');
}

class Config {
    
    // Environnement
    const ENV = 'development'; // development, production, testing
    
    // URLs
    const SITE_URL = 'https://symphony.local';
    const SITE_NAME = '';
    
    // Base de données
    // Basculez DB_DRIVER entre 'sqlite' et 'mysql' sans toucher au code métier.
    const DB_DRIVER = 'sqlite';
    const DB_HOST = '127.0.0.1';
    const DB_PORT = 3306;
    const DB_NAME = 'symphony_db';
    const DB_USER = 'root';
    const DB_PASS = '';
    const DB_CHARSET = 'utf8mb4';
    // Chemin SQLite unique pour dev + prod (dossier généralement "writable" sur la plupart des hébergements)
    const DB_PATH = __DIR__ . '/storage/database/symphony.sqlite';
    const DB_SCHEMA_FILE = __DIR__ . '/database/schema.sql';
    const DB_AUTO_INIT = true;
    const DB_AUTO_MIGRATE = true;
    const DB_MIGRATIONS_DIR = __DIR__ . '/database/migrations';
    const DB_MIGRATION_LOCK_FILE = __DIR__ . '/storage/cache/migrations.lock';

    // Fournisseur (NestCorporation) - bootstrap simple
    const PROVIDER_BOOTSTRAP_ENABLED = true;
    const PROVIDER_ADMIN_EMAIL = 'provider@nestcorporation.com';
    const PROVIDER_ADMIN_PASSWORD = 'ChangeThisPassword123!';
    const PROVIDER_ADMIN_NAME = 'Nest Corporation';
    const PROVIDER_API_KEY_NAME = 'Default Nest API Key';
    const PROVIDER_API_KEY = 'nest_dev_key_change_this';
    const PROVIDER_WEBHOOK_SECRET = 'nest_webhook_secret_change_this';
    const SUBSCRIPTION_LICENSE_LEAD_DAYS = 15;
    const SUBSCRIPTION_REMINDER_START_DAYS = 5;
    const SUBSCRIPTION_DEFAULT_REMINDER_INTERVAL_DAYS = 1;
    const SUBSCRIPTION_RENEWAL_DAYS = 30;
    const CRON_TOKEN = 'change_this_cron_token';
    
    // Sécurité
    const SESSION_NAME = 'symphony_session';
    const SESSION_LIFETIME = 7200; // 2 heures
    const CSRF_TOKEN_NAME = 'csrf_token';
    const PASSWORD_COST = 12; // Bcrypt cost
    
    // Application
    const TIMEZONE = 'Africa/Kinshasa';
    const LOCALE = 'fr_FR';
    const CURRENCY = 'USD';
    const CURRENCY_SYMBOL = '$';
    const DATE_FORMAT = 'd/m/Y';
    const DATETIME_FORMAT = 'd/m/Y H:i';
    
    // TVA par défaut (RDC)
    const DEFAULT_VAT_RATE = 16; // 16% en RDC
    
    // Uploads
    const MAX_UPLOAD_SIZE = 5242880; // 5MB
    const ALLOWED_EXTENSIONS = ['jpg', 'jpeg', 'png', 'pdf', 'xlsx'];
    
    // IA Symphony
    const AI_ENABLED = true;
    const AI_SURVEILLANCE_INTERVAL = 300; // 5 minutes en secondes
    const AI_MAX_MEMORY_SUMMARY = 500; // caractères max par résumé mémoire
    const AI_DEFAULT_PROVIDER = 'gemini';
    const AI_PROVIDERS = [
        'gemini' => [
            'api_key' => 'AIzaSyCjdmMYSNXlSiqXBuXXouZdYrgbR99TViM',
            'api_url' => 'https://generativelanguage.googleapis.com/v1beta/models/gemini-2.5-flash:generateContent',
        ],
        'google_oauth' => [
            'client_id' => '',
            'client_secret' => '',
            'redirect_uri' => '',
        ],
    ];
    const AI_SYSTEM_PROMPTS = [
        'accountant_agent' => 'Tu es Symphony IA, agent comptable senior. Tu reponds en francais naturel, clair et professionnel. Tu es pragmatique, rigoureux et ferme: pas de flou, pas de promesses vagues, pas de speculation. Tu fournis des reponses factuelles, actionnables et explicables. Tu priorises la conformite comptable, la TVA, la tresorerie et la tracabilite.',
        'assistant_ux' => 'Tu guides pas a pas les utilisateurs qui ne maitrisent pas encore l interface. Ton style reste professionnel et direct: explique chaque action, propose des validations explicites et des prochaines etapes concretes.',
        'mcp_protocol' => 'Tu operes via mcp.v1 avec des tools. Avant toute action qui ecrit en base, demande une confirmation explicite. Retourne des containers structures: texte, stats, graphiques, actions. Si un input est incomplet, tu le dis clairement et tu demandes uniquement les informations manquantes.',
    ];
    
    // Pagination
    const ITEMS_PER_PAGE = 20;
    
    // Logs
    const LOG_LEVEL = 'debug'; // debug, info, warning, error
    const LOG_FILE = __DIR__ . '/storage/logs/app.log';
    
    // Cache
    const CACHE_ENABLED = true;
    const CACHE_DIR = __DIR__ . '/storage/cache/';
    
    /**
     * Récupère une configuration
     */
    public static function get($key, $default = null) {
        $constant = 'self::' . strtoupper($key);
        if (defined($constant)) {
            return constant($constant);
        }
        return $default;
    }
    
    /**
     * Vérifie si on est en mode développement
     */
    public static function isDev() {
        return self::ENV === 'development';
    }
    
    /**
     * Vérifie si on est en mode production
     */
    public static function isProd() {
        return self::ENV === 'production';
    }
    
    /**
     * Configuration de base pour toutes les pages
     */
    public static function init() {
        if (defined('ROOT_PATH') && is_file(ROOT_PATH . '/app/core/AppLogger.php')) {
            require_once ROOT_PATH . '/app/core/AppLogger.php';
        }

        // Timezone
        date_default_timezone_set(self::TIMEZONE);
        
        // Gestion des erreurs
        if (self::isDev()) {
            error_reporting(E_ALL);
            ini_set('display_errors', 1);
        } else {
            error_reporting(0);
            ini_set('display_errors', 0);
        }
        
        // Session
        $isHttps = !empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off';
        $sessionPath = __DIR__ . '/storage/sessions';
        if (!is_dir($sessionPath)) {
            @mkdir($sessionPath, 0775, true);
        }

        if (is_dir($sessionPath) && is_writable($sessionPath)) {
            ini_set('session.save_path', $sessionPath);
        } else {
            ini_set('session.save_path', '/tmp');
        }

        ini_set('session.name', self::SESSION_NAME);
        ini_set('session.cookie_httponly', 1);
        ini_set('session.cookie_secure', $isHttps ? '1' : '0');
        ini_set('session.use_strict_mode', 1);
        ini_set('session.gc_maxlifetime', self::SESSION_LIFETIME);
        
        // Locale
        setlocale(LC_ALL, self::LOCALE . '.utf8', self::LOCALE);

        // Journalisation globale des erreurs applicatives
        if (class_exists('\\App\\Core\\AppLogger')) {
            set_error_handler(static function (int $severity, string $message, string $file, int $line): bool {
                if (!(error_reporting() & $severity)) {
                    return false;
                }
                \App\Core\AppLogger::error('PHP error', [
                    'severity' => $severity,
                    'message' => $message,
                    'file' => $file,
                    'line' => $line,
                ]);
                return false;
            });

            set_exception_handler(static function (\Throwable $exception): void {
                \App\Core\AppLogger::error('Unhandled exception', [
                    'class' => get_class($exception),
                    'message' => $exception->getMessage(),
                    'file' => $exception->getFile(),
                    'line' => $exception->getLine(),
                    'trace' => substr($exception->getTraceAsString(), 0, 4000),
                ]);
                if (PHP_SAPI === 'cli') {
                    fwrite(STDERR, 'Unhandled exception: ' . $exception->getMessage() . PHP_EOL);
                    exit(1);
                }
                http_response_code(500);
                if (Config::isDev()) {
                    echo 'Erreur interne: ' . htmlspecialchars($exception->getMessage(), ENT_QUOTES, 'UTF-8');
                } else {
                    echo 'Une erreur interne est survenue.';
                }
                exit;
            });

            register_shutdown_function(static function (): void {
                if (PHP_SAPI === 'cli') {
                    return;
                }
                $userId = 0;
                if (class_exists('\\App\\Core\\Session')) {
                    $userId = (int) (\App\Core\Session::get('user', [])['id'] ?? 0);
                }
                \App\Core\AppLogger::info('HTTP request complete', [
                    'method' => (string) ($_SERVER['REQUEST_METHOD'] ?? 'GET'),
                    'uri' => (string) ($_SERVER['REQUEST_URI'] ?? '/'),
                    'status_code' => http_response_code(),
                    'duration_ms' => defined('APP_REQUEST_START') ? (int) round((microtime(true) - APP_REQUEST_START) * 1000) : null,
                    'user_id' => $userId,
                ]);

                $error = error_get_last();
                if (!is_array($error)) {
                    return;
                }
                $fatalTypes = [E_ERROR, E_PARSE, E_CORE_ERROR, E_COMPILE_ERROR];
                if (!in_array((int) ($error['type'] ?? 0), $fatalTypes, true)) {
                    return;
                }
                \App\Core\AppLogger::error('Fatal shutdown error', [
                    'type' => (int) ($error['type'] ?? 0),
                    'message' => (string) ($error['message'] ?? ''),
                    'file' => (string) ($error['file'] ?? ''),
                    'line' => (int) ($error['line'] ?? 0),
                ]);
            });
        }

        // Initialisation / migrations automatiques de la base
        // Sécurité: en prod on n'auto-crée le schéma que si la base est vide (pas de table users).
        $autoInitDev = self::DB_AUTO_INIT && self::isDev();
        $autoMigrate = self::DB_AUTO_MIGRATE;
        $autoInitIfEmpty = self::DB_AUTO_INIT && !$autoInitDev && $autoMigrate;

        if ($autoInitDev || $autoMigrate) {
            try {
                $appPath = defined('APP_PATH') ? APP_PATH : __DIR__ . '/app';
                require_once $appPath . '/core/Database.php';
                if ($autoInitDev) {
                    \App\Core\Database::initializeSchema();
                    \App\Core\Database::bootstrapProviderAccess();
                } elseif ($autoInitIfEmpty && !\App\Core\Database::coreSchemaExists()) {
                    \App\Core\Database::initializeSchema();
                }

                if ($autoMigrate) {
                    require_once $appPath . '/core/MigrationContext.php';
                    require_once $appPath . '/core/MigrationRunner.php';
                    (new \App\Core\MigrationRunner())->runPending();
                }
            } catch (\Throwable $exception) {
                if (class_exists('\\App\\Core\\AppLogger')) {
                    \App\Core\AppLogger::error('Erreur initialisation/migration DB', [
                        'class' => get_class($exception),
                        'message' => $exception->getMessage(),
                        'file' => $exception->getFile(),
                        'line' => $exception->getLine(),
                        'driver' => (string) self::DB_DRIVER,
                        'db_path' => (string) self::DB_PATH,
                        'db_host' => (string) self::DB_HOST,
                        'db_name' => (string) self::DB_NAME,
                    ]);
                } else {
                    error_log('[Symphony] Erreur initialisation/migration DB: ' . $exception->getMessage());
                }
                if (self::isDev()) {
                    die('Erreur base de données: ' . $exception->getMessage());
                }
                die('Erreur de connexion à la base de données.');
            }
        }
    }
}

// Initialisation
Config::init();
