<?php
// voir_fiche_paie.php - Affichage détaillé d'une fiche de paie

session_start();
require_once 'database.php';
require_once 'calcul_paie_complet.php';

// Vérifier les droits
if(!isset($_SESSION['user_id'])) {
    header('Location: login.php');
    exit;
}

$type_utilisateur = $_SESSION['type_utilisateur'] ?? '';
$role_nom = $_SESSION['role_nom'] ?? '';
$roles_autorises = ['SUPERVISEUR', 'DAF', 'DG'];

$acces_autorise = false;
if($type_utilisateur == 'utilisateur' && in_array($role_nom, $roles_autorises)) {
    $acces_autorise = true;
} elseif($type_utilisateur == 'personnel' && in_array($role_nom, $roles_autorises)) {
    $acces_autorise = true;
}

if(!$acces_autorise) {
    header('Location: acces_refuse.php');
    exit;
}

$id_fiche = (int)($_GET['id'] ?? 0);

if(!$id_fiche) {
    header('Location: admin_generer_paie.php');
    exit;
}

// Récupérer la fiche de paie
$stmt = $pdo->prepare("
    SELECT f.*
    FROM fiches_paie f
    WHERE f.id_fiche = ?
");
$stmt->execute([$id_fiche]);
$fiche = $stmt->fetch();

if(!$fiche) {
    header('Location: admin_generer_paie.php');
    exit;
}

// Récupérer le nom de l'employé selon son type
if($fiche['type_employe'] === 'enseignant') {
    $stmt = $pdo->prepare("
        SELECT e.nom, e.prenom, e.matricule, e.statut_emploi, n.libelle as cycle
        FROM enseignants e
        LEFT JOIN niveaux n ON e.id_niveau = n.id_niveau
        WHERE e.id_enseignant = ?
    ");
    $stmt->execute([$fiche['id_utilisateur']]);
    $employe = $stmt->fetch();
} else {
    $stmt = $pdo->prepare("
        SELECT p.nom, p.prenom, p.matricule, p.fonction
        FROM personnel_administratif p
        WHERE p.id_personnel = ?
    ");
    $stmt->execute([$fiche['id_utilisateur']]);
    $employe = $stmt->fetch();
}

// Récupérer les détails journaliers
$stmt = $pdo->prepare("
    SELECT * FROM detail_heures_journalieres 
    WHERE id_fiche = ? 
    ORDER BY date_jour ASC
");
$stmt->execute([$id_fiche]);
$details = $stmt->fetchAll();

$mois_fr = [
    1 => 'Janvier', 2 => 'Février', 3 => 'Mars', 4 => 'Avril',
    5 => 'Mai', 6 => 'Juin', 7 => 'Juillet', 8 => 'Août',
    9 => 'Septembre', 10 => 'Octobre', 11 => 'Novembre', 12 => 'Décembre'
];

// Statistiques des détails
$total_jours = count($details);
$total_presents = 0;
$total_retards = 0;
$total_heures_journalieres = 0;

foreach($details as $d) {
    if($d['statut'] === 'present') $total_presents++;
    if($d['minutes_retard'] > 0) $total_retards++;
    $total_heures_journalieres += $d['duree'];
}
?>
<!DOCTYPE html>
<html lang="fr">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Fiche de paie - <?= htmlspecialchars($employe['prenom'] . ' ' . $employe['nom']) ?></title>
    <link href="https://cdnjs.cloudflare.com/ajax/libs/bootstrap/5.3.0/css/bootstrap.min.css" rel="stylesheet">
    <link href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.0/css/all.min.css" rel="stylesheet">
    <style>
        :root { --primary: #4A6CF7; --navy: #1A2A3A; --success: #48BB78; --danger: #FC8181; --warning: #F6AD55; }
        body { font-family: 'Inter', sans-serif; background: #F8F9FA; padding: 20px; }
        .container { max-width: 1200px; margin: 0 auto; }
        .card { border: none; border-radius: 16px; box-shadow: 0 2px 10px rgba(0,0,0,0.04); margin-bottom: 20px; }
        .card-header { background: white; border-bottom: 1px solid #e9ecef; padding: 16px 24px; font-weight: 700; }
        .badge-statut { padding: 6px 16px; border-radius: 20px; font-weight: 600; font-size: 0.85rem; }
        .badge-EN_ATTENTE { background: #FEE2E2; color: #991B1B; }
        .badge-PARTIEL { background: #FEF3C7; color: #92400E; }
        .badge-PAYE { background: #D1FAE5; color: #065F46; }
        .info-grid { display: grid; grid-template-columns: repeat(auto-fit, minmax(200px, 1fr)); gap: 15px; }
        .info-item { padding: 12px; background: #F8FAFC; border-radius: 8px; }
        .info-item .label { font-size: 0.75rem; color: #6c757d; text-transform: uppercase; }
        .info-item .value { font-size: 1.1rem; font-weight: 600; color: var(--navy); }
        .stat-box { text-align: center; padding: 15px; border-radius: 10px; }
        .stat-box .number { font-size: 1.8rem; font-weight: 800; }
        .stat-box .label { font-size: 0.8rem; color: #6c757d; }
        .stat-box.bg-success-light { background: #D1FAE5; }
        .stat-box.bg-warning-light { background: #FEF3C7; }
        .stat-box.bg-danger-light { background: #FEE2E2; }
        .stat-box.bg-info-light { background: #DBEAFE; }
        .stat-box .number.text-success { color: var(--success); }
        .stat-box .number.text-warning { color: var(--warning); }
        .stat-box .number.text-danger { color: var(--danger); }
        .stat-box .number.text-primary { color: var(--primary); }
        .btn-print { background: var(--navy); color: white; padding: 10px 20px; border: none; border-radius: 10px; font-weight: 600; }
        .btn-print:hover { background: #2C3E50; color: white; }
        .btn-pdf { background: var(--danger); color: white; padding: 10px 20px; border: none; border-radius: 10px; font-weight: 600; }
        .btn-pdf:hover { background: #DC3545; color: white; }
        .btn-back { background: #6c757d; color: white; padding: 10px 20px; border: none; border-radius: 10px; font-weight: 600; text-decoration: none; }
        .btn-back:hover { background: #5a6268; color: white; }
        .table-details th { background: #F8FAFC; font-weight: 600; }
        .text-retard { color: var(--danger); font-weight: 600; }
        .text-present { color: var(--success); font-weight: 600; }
        .total-row { background: #F8FAFC; font-weight: 700; }
        .signature-area { margin-top: 30px; border-top: 2px solid #e9ecef; padding-top: 20px; }
        .signature-box { display: flex; justify-content: space-between; margin-top: 40px; }
        .signature-line { width: 200px; border-bottom: 1px solid #333; margin-top: 30px; }
        @media print {
            .no-print { display: none !important; }
            .card { box-shadow: none !important; border: 1px solid #ddd !important; }
            body { background: white !important; padding: 0 !important; }
            .signature-line { border-bottom: 1px solid #333 !important; }
        }
    </style>
</head>
<body>

<div class="container" id="fiche-paie">
    <!-- En-tête -->
    <div class="card">
        <div class="card-header d-flex justify-content-between align-items-center">
            <div>
                <h3 class="mb-0"><i class="fas fa-file-invoice text-primary"></i> Fiche de Paie</h3>
                <small class="text-muted"><?= $mois_fr[$fiche['mois']] . ' ' . $fiche['annee'] ?></small>
            </div>
            <div>
                <span class="badge-statut badge-<?= $fiche['statut'] ?>">
                    <?= $fiche['statut'] === 'PAYE' ? '✅ Payé' : ($fiche['statut'] === 'PARTIEL' ? '⏳ Partiel' : '⭕ En attente') ?>
                </span>
            </div>
        </div>
        <div class="card-body">
            <!-- Infos employé -->
            <div class="info-grid">
                <div class="info-item">
                    <div class="label">Employé</div>
                    <div class="value"><?= htmlspecialchars($employe['prenom'] . ' ' . $employe['nom']) ?></div>
                </div>
                <div class="info-item">
                    <div class="label">Matricule</div>
                    <div class="value"><?= htmlspecialchars($employe['matricule'] ?? '-') ?></div>
                </div>
                <div class="info-item">
                    <div class="label">Type</div>
                    <div class="value">
                        <span class="badge <?= $fiche['type_employe'] === 'enseignant' ? 'bg-info' : 'bg-success' ?>">
                            <?= $fiche['type_employe'] === 'enseignant' ? 'Enseignant' : 'Personnel' ?>
                        </span>
                    </div>
                </div>
                <div class="info-item">
                    <div class="label">Cycle / Fonction</div>
                    <div class="value"><?= htmlspecialchars($employe['cycle'] ?? $employe['fonction'] ?? '-') ?></div>
                </div>
                <div class="info-item">
                    <div class="label">Statut emploi</div>
                    <div class="value"><?= htmlspecialchars($employe['statut_emploi'] ?? 'PERMANENT') ?></div>
                </div>
                <div class="info-item">
                    <div class="label">Date génération</div>
                    <div class="value"><?= date('d/m/Y', strtotime($fiche['date_generation'])) ?></div>
                </div>
            </div>
        </div>
    </div>

    <!-- Statistiques rapides -->
    <div class="row g-3 mb-4">
        <div class="col-md-3">
            <div class="stat-box bg-success-light">
                <div class="number text-success"><?= $total_presents ?></div>
                <div class="label">Jours présents</div>
            </div>
        </div>
        <div class="col-md-3">
            <div class="stat-box bg-warning-light">
                <div class="number text-warning"><?= $total_retards ?></div>
                <div class="label">Jours avec retard</div>
            </div>
        </div>
        <div class="col-md-3">
            <div class="stat-box bg-info-light">
                <div class="number text-primary"><?= number_format($total_heures_journalieres, 1, ',', ' ') ?></div>
                <div class="label">Heures totales</div>
            </div>
        </div>
        <div class="col-md-3">
            <div class="stat-box bg-danger-light">
                <div class="number text-danger"><?= number_format($fiche['minutes_retard'] ?? 0, 0, ',', ' ') ?></div>
                <div class="label">Minutes de retard</div>
            </div>
        </div>
    </div>

    <!-- Détail des heures journalières -->
    <div class="card">
        <div class="card-header">
            <i class="fas fa-clock"></i> Détail des heures travaillées
        </div>
        <div class="card-body p-0">
            <div class="table-responsive">
                <table class="table table-striped table-hover mb-0">
                    <thead>
                        <tr>
                            <th>Date</th>
                            <th>Arrivée</th>
                            <th>Départ</th>
                            <th>Durée (h)</th>
                            <th>Retard (min)</th>
                            <th>Heures validées</th>
                            <th>Heures annulées</th>
                            <th>Statut</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php if(empty($details)): ?>
                            <tr>
                                <td colspan="8" class="text-center py-4 text-muted">
                                    <i class="fas fa-info-circle"></i> Aucune présence enregistrée pour ce mois
                                </td>
                            </tr>
                        <?php else: ?>
                            <?php foreach($details as $d): ?>
                            <tr>
                                <td><?= date('d/m/Y', strtotime($d['date_jour'])) ?></td>
                                <td><?= $d['heure_arrivee'] ?? '-' ?></td>
                                <td><?= $d['heure_depart'] ?? '-' ?></td>
                                <td><?= number_format($d['duree'], 2, ',', ' ') ?></td>
                                <td class="<?= $d['minutes_retard'] > 10 ? 'text-retard' : '' ?>">
                                    <?= $d['minutes_retard'] ?>
                                    <?php if($d['minutes_retard'] > 10): ?> ⚠️<?php endif; ?>
                                </td>
                                <td><?= number_format($d['heures_validees'] ?? $d['duree'], 2, ',', ' ') ?></td>
                                <td class="text-danger"><?= number_format($d['heures_annulees'] ?? 0, 2, ',', ' ') ?></td>
                                <td>
                                    <span class="badge <?= $d['statut'] === 'present' ? 'bg-success' : 'bg-warning' ?>">
                                        <?= $d['statut'] === 'present' ? '✅ Présent' : '⏳ Retard' ?>
                                    </span>
                                </td>
                            </tr>
                            <?php endforeach; ?>
                            <!-- Ligne des totaux -->
                            <tr class="total-row">
                                <td colspan="3"><strong>TOTAUX</strong></td>
                                <td><strong><?= number_format($total_heures_journalieres, 2, ',', ' ') ?></strong></td>
                                <td><strong><?= $fiche['minutes_retard'] ?? 0 ?></strong></td>
                                <td><strong><?= number_format($fiche['heures_travaillees'], 2, ',', ' ') ?></strong></td>
                                <td class="text-danger"><strong><?= number_format($fiche['heures_annulees'] ?? 0, 2, ',', ' ') ?></strong></td>
                                <td></td>
                            </tr>
                        <?php endif; ?>
                    </tbody>
                </table>
            </div>
        </div>
    </div>

    <!-- Récapitulatif financier -->
    <div class="card">
        <div class="card-header">
            <i class="fas fa-money-bill-wave"></i> Récapitulatif financier
        </div>
        <div class="card-body">
            <div class="row">
                <div class="col-md-6">
                    <table class="table table-borderless">
                        <tbody>
                            <tr>
                                <td><strong>Salaire base</strong></td>
                                <td class="text-end"><?= number_format($fiche['salaire_base'], 0, ',', ' ') ?> FCFA</td>
                            </tr>
                            <tr>
                                <td><strong>Primes</strong></td>
                                <td class="text-end text-success">+ <?= number_format($fiche['primes'] ?? 0, 0, ',', ' ') ?> FCFA</td>
                            </tr>
                            <tr>
                                <td><strong>Retenues</strong></td>
                                <td class="text-end text-danger">- <?= number_format($fiche['retenues'] ?? 0, 0, ',', ' ') ?> FCFA</td>
                            </tr>
                            <tr>
                                <td><strong>Pénalités de retard</strong></td>
                                <td class="text-end text-danger">- <?= number_format($fiche['penalites_retard'], 0, ',', ' ') ?> FCFA</td>
                            </tr>
                            <tr style="border-top: 2px solid var(--navy);">
                                <td><strong style="font-size: 1.2rem;">SALAIRE BRUT</strong></td>
                                <td class="text-end" style="font-size: 1.2rem; font-weight: 700;"><?= number_format($fiche['salaire_brut'], 0, ',', ' ') ?> FCFA</td>
                            </tr>
                            <tr style="border-top: 2px solid var(--primary);">
                                <td><strong style="font-size: 1.4rem; color: var(--primary);">SALAIRE NET</strong></td>
                                <td class="text-end" style="font-size: 1.4rem; font-weight: 800; color: var(--primary);"><?= number_format($fiche['salaire_net'], 0, ',', ' ') ?> FCFA</td>
                            </tr>
                        </tbody>
                    </table>
                </div>
                <div class="col-md-6">
                    <div class="card bg-light">
                        <div class="card-body">
                            <h6 class="text-muted">Résumé des paiements</h6>
                            <table class="table table-borderless">
                                <tbody>
                                    <tr>
                                        <td><strong>Montant déjà payé</strong></td>
                                        <td class="text-end text-success"><?= number_format($fiche['montant_paye'] ?? 0, 0, ',', ' ') ?> FCFA</td>
                                    </tr>
                                    <tr>
                                        <td><strong>Reste à payer</strong></td>
                                        <td class="text-end <?= ($fiche['reste'] ?? 0) > 0 ? 'text-danger' : 'text-success' ?>" style="font-size: 1.3rem; font-weight: 700;">
                                            <?= number_format($fiche['reste'] ?? 0, 0, ',', ' ') ?> FCFA
                                        </td>
                                    </tr>
                                    <tr>
                                        <td><strong>Statut</strong></td>
                                        <td class="text-end">
                                            <span class="badge-statut badge-<?= $fiche['statut'] ?>">
                                                <?= $fiche['statut'] === 'PAYE' ? '✅ Payé' : ($fiche['statut'] === 'PARTIEL' ? '⏳ Partiel' : '⭕ En attente') ?>
                                            </span>
                                        </td>
                                    </tr>
                                </tbody>
                            </table>
                        </div>
                    </div>
                </div>
            </div>
        </div>
    </div>

    <!-- Signature -->
    <div class="signature-area">
        <div class="row">
            <div class="col-md-6 text-center">
                <p><strong>Signature de l'employé</strong></p>
                <div class="signature-line mx-auto"></div>
                <p class="text-muted small mt-2">Date: ___/___/______</p>
            </div>
            <div class="col-md-6 text-center">
                <p><strong>Signature de la direction</strong></p>
                <div class="signature-line mx-auto"></div>
                <p class="text-muted small mt-2">Date: ___/___/______</p>
            </div>
        </div>
    </div>

    <!-- Footer -->
    <div class="text-center text-muted mt-4" style="font-size:0.8rem; border-top:1px solid #e9ecef; padding-top:20px;">
        <p>Document généré automatiquement par le système CSHA - <?= date('d/m/Y H:i') ?></p>
        <p>Fiche de paie - <?= $mois_fr[$fiche['mois']] . ' ' . $fiche['annee'] ?></p>
    </div>

    <!-- Boutons d'action -->
    <div class="no-print text-center mt-4">
        <button class="btn btn-print" onclick="window.print()">
            <i class="fas fa-print"></i> Imprimer
        </button>
        <a href="exporter_fiche_pdf.php?id=<?= $fiche['id_fiche'] ?>" class="btn btn-pdf" target="_blank">
            <i class="fas fa-file-pdf"></i> Exporter PDF
        </a>
        <a href="admin_generer_paie.php?mois=<?= $fiche['mois'] ?>&annee=<?= $fiche['annee'] ?>" class="btn btn-back">
            <i class="fas fa-arrow-left"></i> Retour à la liste
        </a>
    </div>
</div>

<script>
// Fonction pour imprimer
function imprimerFiche() {
    window.print();
}
</script>

</body>
</html>