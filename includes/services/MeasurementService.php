<?php

class MeasurementService
{
    private static bool $schemaChecked = false;

    public static function defaultTemplates(): array
    {
        return [
            [
                'slug' => 'blouse',
                'name' => 'બ્લાઉઝ (Blouse)',
                'fields' => ['લંબાઈ', 'છાતી', 'કમર', 'શોલ્ડર', 'બાય લંબાઈ', 'બાય ગોળાઈ', 'આર્મહોલ', 'આગળનું ગળું', 'પાછળનું ગળું', 'ટક્સ પોઇન્ટ'],
            ],
            [
                'slug' => 'kurti',
                'name' => 'કુરતી / ડ્રેસ (Kurti)',
                'fields' => ['લંબાઈ', 'છાતી', 'કમર', 'સીટ / હિપ', 'શોલ્ડર', 'ચાક (Slit)', 'બાય લંબાઈ', 'બાય ગોળાઈ', 'આગળનું ગળું', 'પાછળનું ગળું'],
            ],
            [
                'slug' => 'chaniya_choli',
                'name' => 'ચણિયા ચોળી',
                'fields' => ['ચણિયા લંબાઈ', 'ચણિયા કમર', 'ઘેર', 'ચોળી લંબાઈ', 'છાતી', 'કમર', 'શોલ્ડર', 'બાય લંબાઈ'],
            ],
            [
                'slug' => 'pant',
                'name' => 'પેન્ટ / સલવાર',
                'fields' => ['લંબાઈ', 'કમર', 'સીટ / હિપ', 'થાઈ (જાંઘ)', 'ઘૂંટણ', 'મોરી (પગ નીચે)', 'આસન (Crotch)'],
            ],
        ];
    }

    public static function ensureSchema(): void
    {
        if (self::$schemaChecked) {
            return;
        }
        $pdo = db();

        $pdo->exec("
            CREATE TABLE IF NOT EXISTS measurement_templates (
                id INT AUTO_INCREMENT PRIMARY KEY,
                slug VARCHAR(50) NOT NULL,
                name VARCHAR(120) NOT NULL,
                fields_json TEXT NOT NULL,
                is_active TINYINT(1) NOT NULL DEFAULT 1,
                sort_order INT NOT NULL DEFAULT 0,
                created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
                UNIQUE KEY uq_slug (slug)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
        ");

        $pdo->exec("
            CREATE TABLE IF NOT EXISTS student_measurements (
                id INT AUTO_INCREMENT PRIMARY KEY,
                student_id INT NOT NULL,
                person_name VARCHAR(120) NOT NULL DEFAULT '',
                title VARCHAR(120) NOT NULL,
                category VARCHAR(60) NOT NULL DEFAULT 'blouse',
                measurements_json TEXT NOT NULL,
                extra_fields_json TEXT NULL,
                notes VARCHAR(255) NULL,
                created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
                updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
                INDEX idx_student_id (student_id)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
        ");

        // Ensure new columns exist if student_measurements was created earlier
        try {
            $cols = $pdo->query("SHOW COLUMNS FROM student_measurements")->fetchAll(PDO::FETCH_COLUMN);
            if (!in_array('person_name', $cols, true)) {
                $pdo->exec("ALTER TABLE student_measurements ADD COLUMN person_name VARCHAR(120) NOT NULL DEFAULT '' AFTER student_id");
            }
            if (!in_array('extra_fields_json', $cols, true)) {
                $pdo->exec("ALTER TABLE student_measurements ADD COLUMN extra_fields_json TEXT NULL AFTER measurements_json");
            }
        } catch (Throwable $e) {}

        // Seed default templates if empty
        $cnt = (int)$pdo->query("SELECT COUNT(*) FROM measurement_templates")->fetchColumn();
        if ($cnt === 0) {
            $stmt = $pdo->prepare("INSERT INTO measurement_templates (slug, name, fields_json, sort_order) VALUES (?, ?, ?, ?)");
            foreach (self::defaultTemplates() as $idx => $tpl) {
                $stmt->execute([
                    $tpl['slug'],
                    $tpl['name'],
                    json_encode($tpl['fields'], JSON_UNESCAPED_UNICODE),
                    $idx + 1,
                ]);
            }
        }

        self::$schemaChecked = true;
    }

    public static function getActiveTemplates(): array
    {
        self::ensureSchema();
        $rows = db()->query("SELECT * FROM measurement_templates WHERE is_active = 1 ORDER BY sort_order ASC, id ASC")->fetchAll(PDO::FETCH_ASSOC);
        foreach ($rows as &$r) {
            $r['fields'] = json_decode($r['fields_json'], true) ?: [];
        }
        return $rows;
    }
}
