<?php
// rapports_financiers.php - Page DAF / Administrateur pour la gestion des rapports financiers
session_start();

if (!isset($_SESSION['user_id'])) {
    header('Location: login.php');
    exit;
}

require_once 'database.php';

// Vérification du rôle (DAF, DG, DGA, PROMOTEUR)
$role_nom = $_SESSION['role_nom'] ?? '';
$roles_autorises = ['DAF', 'DG', 'DGA', 'PROMOTEUR'];

if (!in_array($role_nom, $roles_autorises)) {
    header('Location: acces_refuse.php');
    exit;
}

// =========================================================
// FONCTIONS AVEC TYPES CORRIGÉS
// =========================================================

/**
 * Récupère tous les rapports financiers
 * @param PDO $pdo Connexion à la base de données
 * @return array Liste des rapports
 */
function getRapportsFinanciers(PDO $pdo): array {
    try {
        $stmt = $pdo->query("SELECT * FROM rapports_financiers ORDER BY date_creation DESC");
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    } catch (PDOException $e) {
        return [];
    }
}

/**
 * Récupère un rapport spécifique par son ID
 * @param PDO $pdo Connexion à la base de données
 * @param int $reportId ID du rapport
 * @return array|null Les données du rapport ou null
 */
function getRapportById(PDO $pdo, int $reportId): ?array {
    try {
        $stmt = $pdo->prepare("SELECT * FROM rapports_financiers WHERE id_rapport = ?");
        $stmt->execute([$reportId]);
        $result = $stmt->fetch(PDO::FETCH_ASSOC);
        return $result ?: null;
    } catch (PDOException $e) {
        return null;
    }
}

/**
 * Met à jour le statut d'un rapport
 * @param PDO $pdo Connexion à la base de données
 * @param int $reportId ID du rapport
 * @param string $statut Nouveau statut
 * @return bool Succès ou échec
 */
function updateRapportStatut(PDO $pdo, int $reportId, string $statut): bool {
    try {
        $stmt = $pdo->prepare("UPDATE rapports_financiers SET statut = ? WHERE id_rapport = ?");
        return $stmt->execute([$statut, $reportId]);
    } catch (PDOException $e) {
        return false;
    }
}

/**
 * Valide un rapport financier
 */
function validerRapport(PDO $pdo, int $reportId): bool {
    return updateRapportStatut($pdo, $reportId, 'valide');
}

/**
 * Rejette un rapport financier
 */
function rejeterRapport(PDO $pdo, int $reportId): bool {
    return updateRapportStatut($pdo, $reportId, 'rejete');
}

/**
 * Calcule le total des montants d'une liste de rapports
 * @param array $rapports Liste des rapports
 * @return float Total
 */
function calculerTotalMontants(array $rapports): float {
    $total = 0.0;
    foreach ($rapports as $rapport) {
        $total += (float)($rapport['montant'] ?? 0);
    }
    return $total;
}

/**
 * Calcule le solde final après ajout d'un montant
 * @param float $montant Montant à ajouter
 * @param float $solde Solde initial
 * @return float Nouveau solde
 */
function calculerSoldeFinal(float $montant, float $solde): float {
    return $solde + $montant;
}

/**
 * Récupère l'expéditeur d'un rapport
 * @param PDO $pdo Connexion
 * @param int $expediteurId ID de l'utilisateur
 * @return string|null Nom complet de l'expéditeur
 */
function getExpediteurNom(PDO $pdo, int $expediteurId): ?string {
    try {
        $stmt = $pdo->prepare("SELECT CONCAT(nom, ' ', prenom) AS nom_complet FROM utilisateurs WHERE id_utilisateur = ?");
        $stmt->execute([$expediteurId]);
        $result = $stmt->fetchColumn();
        return $result ?: null;
    } catch (PDOException $e) {
        return null;
    }
}

// =========================================================
// TRAITEMENT DES ACTIONS (POST)
// =========================================================
$message = '';
$message_type = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action'])) {
    if ($_POST['action'] === 'valider' && isset($_POST['id_rapport'])) {
        if (validerRapport($pdo, (int)$_POST['id_rapport'])) {
            $message = 'Rapport validé avec succès.';
            $message_type = 'success';
        } else {
            $message = 'Erreur lors de la validation.';
            $message_type = 'error';
        }
    }
    
    if ($_POST['action'] === 'rejeter' && isset($_POST['id_rapport'])) {
        if (rejeterRapport($pdo, (int)$_POST['id_rapport'])) {
            $message = 'Rapport rejeté.';
            $message_type = 'success';
        } else {
            $message = 'Erreur lors du rejet.';
            $message_type = 'error';
        }
    }
}

// =========================================================
// RÉCUPÉRATION DES DONNÉES
// =========================================================
$rapports = getRapportsFinanciers($pdo);
$total_global = calculerTotalMontants($rapports);
$solde_initial = 1000000; // Montant fictif de départ
$solde_final = calculerSoldeFinal($total_global, $solde_initial);

// =========================================================
// HTML
// =========================================================
?>
<!DOCTYPE html>
<html lang="fr">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Rapports Financiers - CSHA</title>
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.0/css/all.min.css">
    <style>
        body { font-family: Arial, sans-serif; background: #f0f4f8; margin: 0; padding: 20px; }
        h1 { color: #0a1628; }
        table { width: 100%; border-collapse: collapse; background: white; border-radius: 10px; overflow: hidden; margin-top: 20px; }
        th, td { padding: 12px 15px; text-align: left; border-bottom: 1px solid #e2e8f0; }
        th { background: #0a1628; color: white; }
        .alert { padding: 15px; border-radius: 8px; margin-bottom: 20px; }
        .alert-success { background: #d1fae5; color: #065f46; }
        .alert-error { background: #fee2e2; color: #991b1b; }
        .btn { padding: 8px 15px; border: none; border-radius: 5px; cursor: pointer; color: white; text-decoration: none; }
        .btn-success { background: #22c55e; }
        .btn-danger { background: #ef4444; }
        .btn-secondary { background: #64748b; }
    </style>
</head>
<body>
    <h1>Rapports Financiers</h1>
    
    <?php if ($message): ?>
        <div class="alert alert-<?= $message_type ?>"><?= $message ?></div>
    <?php endif; ?>

    <div style="display: flex; gap: 20px; margin-bottom: 20px;">
        <div style="background: white; padding: 15px; border-radius: 10px; flex: 1;">
            <strong>Total Global :</strong> <?= number_format($total_global, 0, ',', ' ') ?> FCFA
        </div>
        <div style="background: white; padding: 15px; border-radius: 10px; flex: 1;">
            <strong>Solde Initial :</strong> <?= number_format($solde_initial, 0, ',', ' ') ?> FCFA
        </div>
        <div style="background: white; padding: 15px; border-radius: 10px; flex: 1;">
            <strong>Solde Final Estimé :</strong> <?= number_format($solde_final, 0, ',', ' ') ?> FCFA
        </div>
    </div>

    <h2>Liste des Rapports</h2>
    <table>
        <thead>
            <tr>
                <th>ID</th>
                <th>Titre</th>
                <th>Expéditeur</th>
                <th>Montant</th>
                <th>Statut</th>
                <th>Actions</th>
            </tr>
        </thead>
        <tbody>
            <?php if (empty($rapports)): ?>
                <tr>
                    <td colspan="6" style="text-align:center; color: #64748b;">Aucun rapport financier disponible.</td>
                </tr>
            <?php else: ?>
                <?php foreach ($rapports as $rapport): ?>
                <tr>
                    <td><?= (int)$rapport['id_rapport'] ?></td>
                    <td><?= htmlspecialchars($rapport['titre']) ?></td>
                    <td>
                        <?php 
                        $nom_expediteur = getExpediteurNom($pdo, (int)$rapport['id_utilisateur']);
                        echo htmlspecialchars($nom_expediteur ?? 'Inconnu');
                        ?>
                    </td>
                    <td><?= number_format((float)$rapport['montant'], 0, ',', ' ') ?> FCFA</td>
                    <td><?= htmlspecialchars($rapport['statut']) ?></td>
                    <td>
                        <?php if ($rapport['statut'] === 'en_attente'): ?>
                            <form method="POST" style="display:inline;">
                                <input type="hidden" name="action" value="valider">
                                <input type="hidden" name="id_rapport" value="<?= (int)$rapport['id_rapport'] ?>">
                                <button type="submit" class="btn btn-success">Valider</button>
                            </form>
                            <form method="POST" style="display:inline;">
                                <input type="hidden" name="action" value="rejeter">
                                <input type="hidden" name="id_rapport" value="<?= (int)$rapport['id_rapport'] ?>">
                                <button type="submit" class="btn btn-danger">Rejeter</button>
                            </form>
                        <?php else: ?>
                            <span style="color: #64748b;">Traité</span>
                        <?php endif; ?>
                    </td>
                </tr>
                <?php endforeach; ?>
            <?php endif; ?>
        </tbody>
    </table>
</body>
</html>