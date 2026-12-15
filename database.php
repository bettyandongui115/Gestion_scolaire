<?php
// config/database.php
define('DB_HOST', 'localhost');
define('DB_NAME', 'gestion_ecole');  // ⚠️ Vérifiez le nom de votre base
define('DB_USER', 'root');
define('DB_PASS', '');

try {
    $pdo = new PDO(
        "mysql:host=" . DB_HOST . ";dbname=" . DB_NAME . ";charset=utf8mb4",
        DB_USER,
        DB_PASS,
        [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_EMULATE_PREPARES => false
        ]
    );
} catch (PDOException $e) {
    die("Erreur de connexion : " . $e->getMessage());
}

$tableAnnees = $pdo->query("SHOW TABLES LIKE 'annees_scolaires'")->fetchColumn();
if ($tableAnnees) {
    $colonnesAnnees = array_column(
        $pdo->query("SHOW COLUMNS FROM annees_scolaires")->fetchAll(),
        'Field'
    );
    $colonneStatut = in_array('active', $colonnesAnnees, true)
        ? 'active'
        : (in_array('statut', $colonnesAnnees, true) ? 'statut' : null);

    if ($colonneStatut !== null
        && in_array('date_debut', $colonnesAnnees, true)
        && in_array('date_fin', $colonnesAnnees, true)) {
        $anneeCourante = $pdo->query("
            SELECT id_annee
            FROM annees_scolaires
            WHERE CURRENT_DATE() BETWEEN date_debut AND date_fin
            ORDER BY date_debut DESC, id_annee DESC
            LIMIT 1
        ")->fetchColumn();
        $anneeCourante = $anneeCourante === false ? null : (int)$anneeCourante;

        $conditionActive = $colonneStatut === 'active' ? 'active = 1' : "statut = 'active'";
        $valeurInactive = $colonneStatut === 'active' ? '0' : "'inactive'";
        $valeurActive = $colonneStatut === 'active' ? '1' : "'active'";
        $anneesActives = array_map('intval', $pdo->query("
            SELECT id_annee
            FROM annees_scolaires
            WHERE $conditionActive
            ORDER BY id_annee
        ")->fetchAll(PDO::FETCH_COLUMN));
        $anneesAttendues = $anneeCourante === null ? [] : [$anneeCourante];

        if ($anneesActives !== $anneesAttendues) {
            $pdo->beginTransaction();
            try {
                if (in_array('archivee', $colonnesAnnees, true)) {
                    $pdo->exec("
                        UPDATE annees_scolaires
                        SET $colonneStatut = $valeurInactive, archivee = 1
                        WHERE $conditionActive
                    ");
                    if ($anneeCourante !== null) {
                        $stmt = $pdo->prepare("
                            UPDATE annees_scolaires
                            SET $colonneStatut = $valeurActive, archivee = 0
                            WHERE id_annee = ?
                        ");
                        $stmt->execute([$anneeCourante]);
                    }
                } else {
                    $pdo->exec("
                        UPDATE annees_scolaires
                        SET $colonneStatut = $valeurInactive
                        WHERE $conditionActive
                    ");
                    if ($anneeCourante !== null) {
                        $stmt = $pdo->prepare("UPDATE annees_scolaires SET $colonneStatut = $valeurActive WHERE id_annee = ?");
                        $stmt->execute([$anneeCourante]);
                    }
                }
                $pdo->commit();
            } catch (Throwable $e) {
                if ($pdo->inTransaction()) {
                    $pdo->rollBack();
                }
                throw $e;
            }
        }
    }
}
?>