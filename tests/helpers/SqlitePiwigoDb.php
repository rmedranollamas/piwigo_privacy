<?php
declare(strict_types=1);

/**
 * Reusable in-memory SQLite Piwigo database harness (`PDO('sqlite::memory:')`)
 * for tests exercising actual SQL emitted by AccessVerifier and FrontController.
 *
 * Provides:
 * - Piwigo schema tables (`images`, `categories`, `image_category`, `image_format`, `pshare_keys`)
 *   with case-insensitive `COLLATE NOCASE` text columns matching MySQL `utf8mb4_unicode_ci`
 * - Configurable SQLite `NOW()` UDF (`setNow()`)
 * - MySQL-compatible `LIKE` UDF (case-insensitive with `\` escape character)
 * - MySQL single-quoted string literal translation (`\'`, `\\`, `\n`, `\r`, `\0`, `\"`, `\Z`)
 * - Seeding helpers and global `pwg_query` / `pwg_db_fetch_assoc` / `pwg_db_real_escape_string` /
 *   `get_sql_condition_FandF` wiring
 */
final class SqlitePiwigoDb
{
    private static ?self $activeInstance = null;

    private \PDO $pdo;
    private string $tablePrefix;
    private string $imagesTable;
    private string $categoriesTable;
    private string $imageCategoryTable;
    private string $imageFormatTable;
    private string $pshareKeysTable;
    private string $now;

    /** @var callable(): array<mixed>|null */
    private $userProvider = null;

    /** @var list<string> */
    private array $queryLog = [];

    public function __construct(string $tablePrefix = 'piwigo_', ?string $now = null)
    {
        $this->tablePrefix = $tablePrefix;
        $this->imagesTable = defined('IMAGES_TABLE') ? (string) constant('IMAGES_TABLE') : $tablePrefix . 'images';
        $this->categoriesTable = defined('CATEGORIES_TABLE') ? (string) constant('CATEGORIES_TABLE') : $tablePrefix . 'categories';
        $this->imageCategoryTable = defined('IMAGE_CATEGORY_TABLE') ? (string) constant('IMAGE_CATEGORY_TABLE') : $tablePrefix . 'image_category';
        $this->imageFormatTable = defined('IMAGE_FORMAT_TABLE') ? (string) constant('IMAGE_FORMAT_TABLE') : $tablePrefix . 'image_format';
        $this->pshareKeysTable = defined('PSHARE_KEYS_TABLE') ? (string) constant('PSHARE_KEYS_TABLE') : $tablePrefix . 'pshare_keys';
        $this->now = $now ?? gmdate('Y-m-d H:i:s');

        $this->pdo = class_exists(\Pdo\Sqlite::class)
            ? new \Pdo\Sqlite('sqlite::memory:')
            : new \PDO('sqlite::memory:');
        $this->pdo->setAttribute(\PDO::ATTR_ERRMODE, \PDO::ERRMODE_EXCEPTION);
        $this->pdo->setAttribute(\PDO::ATTR_DEFAULT_FETCH_MODE, \PDO::FETCH_ASSOC);

        $this->registerSqliteFunctions();
        $this->createSchema();
    }

    /**
     * Defines Piwigo table constants if they are not already defined.
     */
    public static function defineTableConstants(string $tablePrefix = 'piwigo_'): void
    {
        defined('IMAGES_TABLE') or define('IMAGES_TABLE', $tablePrefix . 'images');
        defined('CATEGORIES_TABLE') or define('CATEGORIES_TABLE', $tablePrefix . 'categories');
        defined('IMAGE_CATEGORY_TABLE') or define('IMAGE_CATEGORY_TABLE', $tablePrefix . 'image_category');
        defined('IMAGE_FORMAT_TABLE') or define('IMAGE_FORMAT_TABLE', $tablePrefix . 'image_format');
        defined('PSHARE_KEYS_TABLE') or define('PSHARE_KEYS_TABLE', $tablePrefix . 'pshare_keys');
    }

    /**
     * Returns the currently bound global SqlitePiwigoDb instance.
     */
    public static function active(): self
    {
        if (self::$activeInstance === null) {
            throw new \RuntimeException('No active SqlitePiwigoDb instance bound to global functions.');
        }

        return self::$activeInstance;
    }

    /**
     * Binds this instance as the active global DB and installs Piwigo DB/ACL functions
     * (`pwg_query`, `pwg_db_fetch_assoc`, `pwg_db_real_escape_string`, `get_sql_condition_FandF`).
     *
     * @param callable(): array<mixed>|null $userProvider Optional callback returning current Piwigo $user array; defaults to $GLOBALS['user'].
     */
    public function installGlobalFunctions(?callable $userProvider = null): void
    {
        self::defineTableConstants($this->tablePrefix);
        self::$activeInstance = $this;
        $this->userProvider = $userProvider;

        if (!function_exists('pwg_query')) {
            function pwg_query(string $query): \PDOStatement
            {
                return \SqlitePiwigoDb::active()->query($query);
            }
        }

        if (!function_exists('pwg_db_fetch_assoc')) {
            function pwg_db_fetch_assoc(mixed $result): array|false
            {
                if ($result instanceof \PDOStatement) {
                    return \SqlitePiwigoDb::active()->fetchAssoc($result);
                }

                return false;
            }
        }

        if (!function_exists('pwg_db_real_escape_string')) {
            function pwg_db_real_escape_string(string $s): string
            {
                return \SqlitePiwigoDb::active()->escapeString($s);
            }
        }

        if (!function_exists('get_sql_condition_FandF')) {
            /**
             * @param array<string, string> $condition_fields
             */
            function get_sql_condition_FandF(
                array $condition_fields,
                ?string $prefix_condition = null,
                bool $force_one_condition = false,
            ): string {
                return \SqlitePiwigoDb::active()->buildSqlConditionFandF(
                    $condition_fields,
                    $prefix_condition,
                    $force_one_condition
                );
            }
        }
    }

    /**
     * Updates the simulated database clock returned by SQL `NOW()`.
     */
    public function setNow(string $timestamp): void
    {
        $this->now = $timestamp;
    }

    public function getNow(): string
    {
        return $this->now;
    }

    /**
     * Overrides the user-array provider used by `get_sql_condition_FandF()`.
     *
     * @param callable(): array<mixed>|null $userProvider
     */
    public function setUserProvider(?callable $userProvider): void
    {
        $this->userProvider = $userProvider;
    }

    public function pdo(): \PDO
    {
        return $this->pdo;
    }

    /**
     * @return list<string>
     */
    public function getQueryLog(): array
    {
        return $this->queryLog;
    }

    public function getLastQuery(): ?string
    {
        if ($this->queryLog === []) {
            return null;
        }

        return $this->queryLog[count($this->queryLog) - 1];
    }

    public function clearQueryLog(): void
    {
        $this->queryLog = [];
    }

    /**
     * Inserts or replaces a row in `images`.
     */
    public function seedImage(
        int $id,
        string $path,
        int $level = 0,
        ?int $width = null,
        ?int $height = null,
        ?string $representativeExt = null,
        int $rotation = 0,
        ?string $coi = null,
        ?string $file = null,
    ): void {
        $stmt = $this->pdo->prepare(
            'INSERT OR REPLACE INTO `' . $this->imagesTable . '` '
            . '(id, path, level, width, height, representative_ext, rotation, coi, file) '
            . 'VALUES (:id, :path, :level, :width, :height, :rep, :rotation, :coi, :file)'
        );
        $stmt->execute([
            ':id' => $id,
            ':path' => $path,
            ':level' => $level,
            ':width' => $width,
            ':height' => $height,
            ':rep' => $representativeExt,
            ':rotation' => $rotation,
            ':coi' => $coi,
            ':file' => $file,
        ]);
    }

    /**
     * Updates selected columns of an existing image row.
     *
     * @param array<string, int|string|null> $columns
     */
    public function updateImage(int $id, array $columns): void
    {
        if ($columns === []) {
            return;
        }

        $allowed = ['path', 'level', 'width', 'height', 'representative_ext', 'rotation', 'coi', 'file'];
        $sets = [];
        $params = [':id' => $id];
        foreach ($columns as $col => $val) {
            if (!in_array($col, $allowed, true)) {
                throw new \InvalidArgumentException('Unsupported image column: ' . $col);
            }
            $sets[] = '`' . $col . '` = :' . $col;
            $params[':' . $col] = $val;
        }

        $stmt = $this->pdo->prepare(
            'UPDATE `' . $this->imagesTable . '` SET ' . implode(', ', $sets) . ' WHERE id = :id'
        );
        $stmt->execute($params);
    }

    public function deleteImage(int $id): void
    {
        $stmt = $this->pdo->prepare('DELETE FROM `' . $this->imagesTable . '` WHERE id = :id');
        $stmt->execute([':id' => $id]);
    }

    /**
     * Inserts or replaces a category row in `categories`.
     */
    public function seedCategory(
        int $id,
        string $name = '',
        string $status = 'public',
        ?string $uppercats = null,
    ): void {
        $stmt = $this->pdo->prepare(
            'INSERT OR REPLACE INTO `' . $this->categoriesTable . '` (id, name, status, uppercats) '
            . 'VALUES (:id, :name, :status, :uppercats)'
        );
        $stmt->execute([
            ':id' => $id,
            ':name' => $name !== '' ? $name : 'Category ' . $id,
            ':status' => $status,
            ':uppercats' => $uppercats ?? (string) $id,
        ]);
    }

    /**
     * Links an image to a single category (idempotent).
     */
    public function linkImageCategory(int $imageId, int $categoryId, ?int $rank = null): void
    {
        $stmt = $this->pdo->prepare(
            'INSERT OR REPLACE INTO `' . $this->imageCategoryTable . '` (image_id, category_id, rank) '
            . 'VALUES (:img, :cat, :rank)'
        );
        $stmt->execute([
            ':img' => $imageId,
            ':cat' => $categoryId,
            ':rank' => $rank,
        ]);
    }

    /**
     * Links an image to multiple categories.
     *
     * @param list<int> $categoryIds
     */
    public function linkImageCategories(int $imageId, array $categoryIds): void
    {
        foreach ($categoryIds as $cid) {
            $this->linkImageCategory($imageId, $cid);
        }
    }

    public function unlinkImageCategories(int $imageId): void
    {
        $stmt = $this->pdo->prepare('DELETE FROM `' . $this->imageCategoryTable . '` WHERE image_id = :img');
        $stmt->execute([':img' => $imageId]);
    }

    /**
     * Inserts or replaces a format sidecar row in `image_format`.
     */
    public function seedFormat(int $imageId, string $ext, ?int $formatId = null, ?int $filesize = null): void
    {
        if ($formatId !== null) {
            $stmt = $this->pdo->prepare(
                'INSERT OR REPLACE INTO `' . $this->imageFormatTable . '` (format_id, image_id, ext, filesize) '
                . 'VALUES (:fid, :img, :ext, :sz)'
            );
            $stmt->execute([
                ':fid' => $formatId,
                ':img' => $imageId,
                ':ext' => $ext,
                ':sz' => $filesize,
            ]);
            return;
        }

        $stmt = $this->pdo->prepare(
            'INSERT INTO `' . $this->imageFormatTable . '` (image_id, ext, filesize) '
            . 'VALUES (:img, :ext, :sz)'
        );
        $stmt->execute([
            ':img' => $imageId,
            ':ext' => $ext,
            ':sz' => $filesize,
        ]);
    }

    /**
     * Inserts or replaces a Piwigo-private_share token in `pshare_keys`.
     */
    public function seedPshareKey(string $uuid, int $imageId, ?string $expireOn = null): void
    {
        $stmt = $this->pdo->prepare(
            'INSERT OR REPLACE INTO `' . $this->pshareKeysTable . '` (uuid, image_id, expire_on) '
            . 'VALUES (:uuid, :img, :exp)'
        );
        $stmt->execute([
            ':uuid' => $uuid,
            ':img' => $imageId,
            ':exp' => $expireOn,
        ]);
    }

    public function deletePshareKey(string $uuid): void
    {
        $stmt = $this->pdo->prepare('DELETE FROM `' . $this->pshareKeysTable . '` WHERE uuid = :uuid');
        $stmt->execute([':uuid' => $uuid]);
    }

    /**
     * Truncates all seeded rows across all 5 tables and clears the query log.
     */
    public function resetData(): void
    {
        foreach ([
            $this->imageFormatTable,
            $this->pshareKeysTable,
            $this->imageCategoryTable,
            $this->imagesTable,
            $this->categoriesTable,
        ] as $table) {
            $this->pdo->exec('DELETE FROM `' . $table . '`');
        }
        $this->queryLog = [];
    }

    /**
     * MySQL-compatible string escaping matching `mysqli_real_escape_string` semantics.
     */
    public function escapeString(string $value): string
    {
        return strtr($value, [
            "\0" => '\\0',
            "\n" => '\\n',
            "\r" => '\\r',
            '\\' => '\\\\',
            "'" => "\\'",
            '"' => '\\"',
            "\x1a" => '\\Z',
        ]);
    }

    /**
     * Executes a MySQL-dialect SELECT query against the in-memory SQLite database.
     */
    public function query(string $sql): \PDOStatement
    {
        $this->queryLog[] = $sql;
        $sqliteSql = $this->translateMysqlSql($sql);
        try {
            $stmt = $this->pdo->query($sqliteSql);
        } catch (\PDOException $e) {
            throw new \PDOException(
                $e->getMessage()
                . ' [sqliteVer=' . (string) $this->pdo->getAttribute(\PDO::ATTR_SERVER_VERSION)
                . ' | sqliteSql=' . $sqliteSql
                . ' | rawSql=' . $sql . ']',
                (int) $e->getCode(),
                $e
            );
        }
        if (!$stmt instanceof \PDOStatement) {
            throw new \RuntimeException('SQLite query did not return a PDOStatement: ' . $sql);
        }

        return $stmt;
    }

    /**
     * Fetches the next associative row from a PDOStatement, or false when exhausted.
     *
     * @return array<string, mixed>|false
     */
    public function fetchAssoc(\PDOStatement $stmt): array|false
    {
        $row = $stmt->fetch(\PDO::FETCH_ASSOC);

        return is_array($row) ? $row : false;
    }

    /**
     * Realistic implementation of Piwigo's `get_sql_condition_FandF()` for SQL ACL queries.
     *
     * @param array<string, string> $conditionFields
     */
    public function buildSqlConditionFandF(
        array $conditionFields,
        ?string $prefixCondition = null,
        bool $forceOneCondition = false,
    ): string {
        $user = $this->resolveUser();
        $parts = [];

        $forbiddenCats = $this->parseIntCsv($user['forbidden_categories'] ?? '');
        if ($forbiddenCats !== [] && isset($conditionFields['forbidden_categories'])) {
            $parts[] = $conditionFields['forbidden_categories'] . ' NOT IN (' . implode(',', $forbiddenCats) . ')';
        }

        $visibleCats = $this->parseIntCsv($user['visible_categories'] ?? '');
        if ($visibleCats !== [] && isset($conditionFields['visible_categories'])) {
            $parts[] = $conditionFields['visible_categories'] . ' IN (' . implode(',', $visibleCats) . ')';
        }

        $imageAccessIds = $this->parseIntCsv($user['image_access_list'] ?? '');
        $imageAccessType = strtoupper(trim(is_string($user['image_access_type'] ?? null) ? $user['image_access_type'] : 'NOT IN'));
        if ($imageAccessIds !== [] && isset($conditionFields['forbidden_images'])) {
            $op = $imageAccessType === 'IN' ? 'IN' : 'NOT IN';
            $parts[] = $conditionFields['forbidden_images'] . ' ' . $op . ' (' . implode(',', $imageAccessIds) . ')';
        }

        if ($imageAccessIds !== [] && $imageAccessType === 'IN' && isset($conditionFields['visible_images'])) {
            $parts[] = $conditionFields['visible_images'] . ' IN (' . implode(',', $imageAccessIds) . ')';
        }

        if (isset($conditionFields['level']) && isset($user['level']) && is_numeric($user['level'])) {
            $parts[] = $conditionFields['level'] . ' <= ' . (int) $user['level'];
        }

        if ($parts === []) {
            return $forceOneCondition ? ($prefixCondition ?? '') . ' 1=1' : '';
        }

        return ($prefixCondition ?? '') . ' (' . implode(' AND ', $parts) . ')';
    }

    private function registerSqliteFunctions(): void
    {
        $this->registerSqliteFunction('NOW', fn (): string => $this->now, 0);

        $likeMatcher = static function (mixed $pattern, mixed $subject, mixed $escape = '\\'): int {
            if ($pattern === null || $subject === null) {
                return 0;
            }
            $p = (string) $pattern;
            $s = (string) $subject;
            $esc = $escape === null ? '' : (string) $escape;

            if ($esc !== '') {
                $regex = (string) preg_replace_callback(
                    '/' . preg_quote($esc, '/') . '(.)|(%)|(_)|(.)/s',
                    static function (array $m): string {
                        if ($m[1] !== null) {
                            return preg_quote($m[1], '/');
                        }
                        if ($m[2] !== null) {
                            return '.*';
                        }
                        if ($m[3] !== null) {
                            return '.';
                        }
                        return preg_quote((string) $m[4], '/');
                    },
                    $p,
                    -1,
                    $count,
                    PREG_UNMATCHED_AS_NULL
                );
            } else {
                $regex = (string) preg_replace_callback(
                    '/(%)|(_)|(.)/s',
                    static function (array $m): string {
                        if ($m[1] !== null) {
                            return '.*';
                        }
                        if ($m[2] !== null) {
                            return '.';
                        }
                        return preg_quote((string) $m[3], '/');
                    },
                    $p,
                    -1,
                    $count,
                    PREG_UNMATCHED_AS_NULL
                );
            }

            $matched = @preg_match('/^' . $regex . '$/siu', $s);
            if ($matched === false) {
                $matched = @preg_match('/^' . $regex . '$/si', $s);
            }

            return $matched === 1 ? 1 : 0;
        };

        $this->registerSqliteFunction('like', $likeMatcher, 2);
        $this->registerSqliteFunction('like', $likeMatcher, 3);
    }

    private function registerSqliteFunction(string $name, callable $callback, int $numArgs): void
    {
        if (class_exists(\Pdo\Sqlite::class) && $this->pdo instanceof \Pdo\Sqlite) {
            $this->pdo->createFunction($name, $callback, $numArgs);
            return;
        }

        $this->pdo->sqliteCreateFunction($name, $callback, $numArgs);
    }

    private function createSchema(): void
    {
        $this->pdo->exec(
            'CREATE TABLE `' . $this->imagesTable . '` ('
            . 'id INTEGER PRIMARY KEY, '
            . 'path TEXT NOT NULL COLLATE NOCASE, '
            . 'level INTEGER NOT NULL DEFAULT 0, '
            . 'width INTEGER DEFAULT NULL, '
            . 'height INTEGER DEFAULT NULL, '
            . 'representative_ext TEXT DEFAULT NULL, '
            . 'rotation INTEGER NOT NULL DEFAULT 0, '
            . 'coi TEXT DEFAULT NULL, '
            . 'file TEXT DEFAULT NULL'
            . ')'
        );
        $this->pdo->exec(
            'CREATE TABLE `' . $this->categoriesTable . '` ('
            . 'id INTEGER PRIMARY KEY, '
            . 'name TEXT NOT NULL DEFAULT \'\', '
            . 'status TEXT NOT NULL DEFAULT \'public\', '
            . 'uppercats TEXT DEFAULT NULL'
            . ')'
        );
        $this->pdo->exec(
            'CREATE TABLE `' . $this->imageCategoryTable . '` ('
            . 'image_id INTEGER NOT NULL, '
            . 'category_id INTEGER NOT NULL, '
            . 'rank INTEGER DEFAULT NULL, '
            . 'PRIMARY KEY (image_id, category_id)'
            . ')'
        );
        $this->pdo->exec(
            'CREATE TABLE `' . $this->imageFormatTable . '` ('
            . 'format_id INTEGER PRIMARY KEY AUTOINCREMENT, '
            . 'image_id INTEGER NOT NULL, '
            . 'ext TEXT NOT NULL COLLATE NOCASE, '
            . 'filesize INTEGER DEFAULT NULL'
            . ')'
        );
        $this->pdo->exec(
            'CREATE TABLE `' . $this->pshareKeysTable . '` ('
            . 'uuid TEXT PRIMARY KEY, '
            . 'image_id INTEGER NOT NULL, '
            . 'expire_on TEXT DEFAULT NULL'
            . ')'
        );
    }

    /**
     * Converts MySQL single-quoted string literals (`\'`, `\\`, `\n`, `\r`, `\0`, `\"`, `\Z`)
     * into standard SQLite string literals (`''` for single quotes, literal `\`).
     * Preserves `\%` and `\_` backslash escapes for the SQLite `like` UDF.
     */
    private function translateMysqlSql(string $sql): string
    {
        $translated = preg_replace_callback(
            '/`(?:``|[^`])*`|\'(?:\\\\.|\'\'|[^\'\\\\])*\'/s',
            static function (array $m): string {
                $token = $m[0];
                if ($token[0] === '`') {
                    return $token;
                }
                $inner = substr($token, 1, -1);
                $converted = (string) preg_replace_callback(
                    '/\\\\(.)/s',
                    static fn (array $esc): string => match ($esc[1]) {
                        '\'' => '\'\'',
                        '\\' => '\\',
                        '"' => '"',
                        'n' => "\n",
                        'r' => "\r",
                        't' => "\t",
                        '0' => "\0",
                        'Z' => "\x1a",
                        'b' => "\x08",
                        '%', '_' => '\\' . $esc[1],
                        default => $esc[1],
                    },
                    $inner
                );
                return '\'' . $converted . '\'';
            },
            $sql
        );

        return is_string($translated) ? $translated : $sql;
    }

    /**
     * @return array<mixed>
     */
    private function resolveUser(): array
    {
        if ($this->userProvider !== null) {
            $u = ($this->userProvider)();
            return is_array($u) ? $u : [];
        }

        return is_array($GLOBALS['user'] ?? null) ? $GLOBALS['user'] : [];
    }

    /**
     * @return list<int>
     */
    private function parseIntCsv(mixed $csv): array
    {
        if (!is_scalar($csv)) {
            return [];
        }
        $raw = trim((string) $csv);
        if ($raw === '') {
            return [];
        }

        $out = [];
        foreach (explode(',', $raw) as $part) {
            $trimmed = trim($part);
            if ($trimmed !== '' && ctype_digit($trimmed)) {
                $out[] = (int) $trimmed;
            }
        }

        return array_values(array_unique($out));
    }
}
