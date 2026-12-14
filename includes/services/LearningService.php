<?php

class LearningService
{
    private static bool $schemaChecked = false;

    public static function defaultCategories(): array
    {
        return [
            'sleeve' => 'સ્લીવ્સ (Sleeve)',
            'blouse' => 'બ્લાઉઝ (Blouse)',
            'kurti' => 'કુર્તી (Kurti)',
            'chaniya_choli' => 'ચણિયા ચોળી (Chaniya Choli)',
            'other' => 'અન્ય (Other)',
        ];
    }

    public static function categories(): array
    {
        self::ensureSchema();
        try {
            $rows = db()->query("SELECT slug, name FROM learning_categories ORDER BY sort_order ASC, id ASC")->fetchAll(PDO::FETCH_KEY_PAIR);
            if (!empty($rows)) {
                return $rows;
            }
        } catch (Throwable $e) {}
        return self::defaultCategories();
    }

    public static function difficulties(): array
    {
        return [
            'basic' => 'Basic',
            'intermediate' => 'Intermediate',
            'advanced' => 'Advanced',
        ];
    }

    public static function ensureSchema(): void
    {
        if (self::$schemaChecked) {
            return;
        }
        $pdo = db();
        $pdo->exec("
            CREATE TABLE IF NOT EXISTS learning_categories (
                id INT AUTO_INCREMENT PRIMARY KEY,
                slug VARCHAR(60) NOT NULL,
                name VARCHAR(120) NOT NULL,
                sort_order INT NOT NULL DEFAULT 0,
                created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
                UNIQUE KEY uq_cat_slug (slug)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
        ");

        $catCnt = (int)$pdo->query("SELECT COUNT(*) FROM learning_categories")->fetchColumn();
        if ($catCnt === 0) {
            $insCat = $pdo->prepare("INSERT INTO learning_categories (slug, name, sort_order) VALUES (?, ?, ?)");
            $idx = 1;
            foreach (self::defaultCategories() as $slug => $name) {
                $insCat->execute([$slug, $name, $idx++]);
            }
        }

        $pdo->exec("
            CREATE TABLE IF NOT EXISTS learning_designs (
                id INT AUTO_INCREMENT PRIMARY KEY,
                category VARCHAR(60) NOT NULL DEFAULT 'other',
                title VARCHAR(150) NOT NULL,
                description TEXT NULL,
                difficulty ENUM('basic', 'intermediate', 'advanced') NOT NULL DEFAULT 'basic',
                est_days INT UNSIGNED NOT NULL DEFAULT 2,
                image_path VARCHAR(255) NOT NULL,
                is_active TINYINT(1) NOT NULL DEFAULT 1,
                created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
                INDEX idx_cat_active (category, is_active)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
        ");

        $pdo->exec("
            CREATE TABLE IF NOT EXISTS student_selected_designs (
                id INT AUTO_INCREMENT PRIMARY KEY,
                student_id INT NOT NULL,
                design_id INT NOT NULL,
                status ENUM('requested', 'in_progress', 'completed') NOT NULL DEFAULT 'requested',
                teacher_note VARCHAR(255) NULL,
                created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
                UNIQUE KEY uq_student_design (student_id, design_id),
                INDEX idx_student (student_id)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
        ");

        $pdo->exec("
            CREATE TABLE IF NOT EXISTS learning_materials (
                id INT AUTO_INCREMENT PRIMARY KEY,
                category VARCHAR(60) NOT NULL DEFAULT 'other',
                batch_id INT NULL,
                title VARCHAR(150) NOT NULL,
                description VARCHAR(255) NULL,
                material_type ENUM('image', 'pdf') NOT NULL DEFAULT 'image',
                file_path VARCHAR(255) NOT NULL,
                is_active TINYINT(1) NOT NULL DEFAULT 1,
                created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
                INDEX idx_mat_active (is_active, category)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
        ");

        try {
            $dCols = $pdo->query("SHOW COLUMNS FROM learning_designs")->fetchAll(PDO::FETCH_COLUMN);
            if (!in_array('difficulty', $dCols, true)) {
                $pdo->exec("ALTER TABLE learning_designs ADD COLUMN difficulty ENUM('basic', 'intermediate', 'advanced') NOT NULL DEFAULT 'basic' AFTER description");
            }
            if (!in_array('est_days', $dCols, true)) {
                $pdo->exec("ALTER TABLE learning_designs ADD COLUMN est_days INT UNSIGNED NOT NULL DEFAULT 2 AFTER difficulty");
            }
            $sCols = $pdo->query("SHOW COLUMNS FROM student_selected_designs")->fetchAll(PDO::FETCH_COLUMN);
            if (!in_array('status', $sCols, true)) {
                $pdo->exec("ALTER TABLE student_selected_designs ADD COLUMN status ENUM('requested', 'in_progress', 'completed') NOT NULL DEFAULT 'requested' AFTER design_id");
            }
            if (!in_array('teacher_note', $sCols, true)) {
                $pdo->exec("ALTER TABLE student_selected_designs ADD COLUMN teacher_note VARCHAR(255) NULL AFTER status");
            }
            $mCols = $pdo->query("SHOW COLUMNS FROM learning_materials")->fetchAll(PDO::FETCH_COLUMN);
            if (!in_array('batch_id', $mCols, true)) {
                $pdo->exec("ALTER TABLE learning_materials ADD COLUMN batch_id INT NULL AFTER category");
            }
            if (!in_array('description', $mCols, true)) {
                $pdo->exec("ALTER TABLE learning_materials ADD COLUMN description VARCHAR(255) NULL AFTER title");
            }
        } catch (Throwable $e) {}

        self::$schemaChecked = true;
    }
}
