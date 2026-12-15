<?php
// sync_salaires_to_fiches.php - Synchroniser les salaires manuels vers les fiches de paie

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
$roles_autorises = ['DAF', 'DG', 'SUPERVISEUR'];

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

$message = '';
$message_type = '';

// Traiter la synchronisation
if(isset($_POST['action']) && $_POST['action'] === 'sync') {
    $id_salaire = (int)($_POST['id_salaire'] ?? 0);
    $mois = (int)($_POST['mois'] ?? date('m'));
    $annee = (int)($_POST['annee'] ?? date('Y'));
    
    if($id_salaire > 0) {
        try {
            // Récupérer le salaire
            $stmt = $pdo->prepare("SELECT * FROM salaires WHERE id_salaire = ?");
            $stmt->execute([$id_salaire]);
            $salaire = $stmt->fetch();
            
            if($salaire) {
                // Vérifier si l'employé existe selon son type
                if($salaire['type_employe'] === 'enseignant') {
                    $stmt = $pdo->prepare("SELECT * FROM enseignants WHERE id_enseignant = ? AND actif = 1");
                    $stmt->execute([$salaire['id_utilisateur']]);
                    $employe = $stmt->fetch();
                } else {
                    $stmt = $pdo->prepare("SELECT * FROM personnel_administratif WHERE id_personnel = ? AND actif = 1");
                    $stmt->execute([$salaire['id_utilisateur']]);
                    $employe = $stmt->fetch();
                }
                
                if(!$employe) {
                    $message = "❌ Employé non trouvé (ID: " . $salaire['id_utilisateur'] . ", Type: " . $salaire['type_employe'] . ")";
                    $message_type = 'danger';
                } else {
                    // Vérifier si une fiche existe déjà
                    $stmt = $pdo->prepare("
                        SELECT id_fiche FROM fiches_paie 
                        WHERE id_utilisateur = ? AND mois = ? AND annee = ? AND type_employe = ?
                    ");
                    $stmt->execute([$salaire['id_utilisateur'], $mois, $annee, $salaire['type_employe']]);
                    $fiche_existante = $stmt->fetch();
                    
                    // Créer les données pour la fiche
                    $donnees = [
                        'type_contrat' => 'PERMANENT',
                        'heures_travaillees' => $salaire['heures_travaillees'] ?? 0,
                        'heures_annulees' => 0,
                        'minutes_retard' => 0,
                        'heures_retard' => 0,
                        'salaire_base' => $salaire['montant'],
                        'salaire_brut' => $salaire['montant'],
                        'salaire_net' => $salaire['salaire_net'],
                        'penalites' => 0,
                        'details' => []
                    ];
                    
                    $gestion = new GestionPaie($pdo, $mois, $annee);
                    
                    if($fiche_existante) {
                        // Mettre à jour la fiche existante
                        $stmt = $pdo->prepare("
                            UPDATE fiches_paie SET
                                salaire_base = ?,
                                primes = ?,
                                retenues = ?,
                                salaire_brut = ?,
                                salaire_net = ?,
                                montant_paye = ?,
                                reste = ?,
                                statut = ?,
                                updated_at = CURRENT_TIMESTAMP
                            WHERE id_fiche = ?
                        ");
                        $stmt->execute([
                            $salaire['montant'],
                            $salaire['primes'] ?? 0,
                            $salaire['retenues'] ?? 0,
                            $salaire['montant'],
                            $salaire['salaire_net'],
                            $salaire['montant_paye'] ?? 0,
                            $salaire['reste'] ?? 0,
                            $salaire['statut'],
                            $fiche_existante['id_fiche']
                        ]);
                        
                        // Marquer comme synchronisé
                        $stmt = $pdo->prepare("UPDATE salaires SET synchronise_vers_liste = 1 WHERE id_salaire = ?");
                        $stmt->execute([$id_salaire]);
                        
                        $message = "✅ Fiche de paie mise à jour avec succès pour " . $employe['prenom'] . ' ' . $employe['nom'];
                        $message_type = 'success';
                    } else {
                        // Créer une nouvelle fiche
                        $fiche_id = $gestion->createFichePaie($salaire['id_utilisateur'], $salaire['type_employe'], $donnees);
                        
                        // Mettre à jour les montants payés
                        if($salaire['montant_paye'] > 0) {
                            $stmt = $pdo->prepare("
                                UPDATE fiches_paie SET
                                    montant_paye = ?,
                                    reste = ?,
                                    statut = ?
                                WHERE id_fiche = ?
                            ");
                            $stmt->execute([
                                $salaire['montant_paye'],
                                $salaire['reste'] ?? 0,
                                $salaire['statut'],
                                $fiche_id
                            ]);
                        }
                        
                        // Marquer comme synchronisé
                        $stmt = $pdo->prepare("UPDATE salaires SET synchronise_vers_liste = 1 WHERE id_salaire = ?");
                        $stmt->execute([$id_salaire]);
                        
                        $message = "✅ Nouvelle fiche de paie créée avec succès pour " . $employe['prenom'] . ' ' . $employe['nom'];
                        $message_type = 'success';
                    }
                }
            } else {
                $message = "❌ Salaire non trouvé.";
                $message_type = 'danger';
            }
        } catch (Exception $e) {
            $message = "❌ Erreur : " . $e->getMessage();
            $message_type = 'danger';
        }
    }
}

// Récupérer les salaires non synchronisés avec les infos employé
$stmt = $pdo->prepare("
    SELECT s.*, 
           CASE 
               WHEN s.type_employe = 'enseignant' THEN e.nom
               WHEN s.type_employe = 'personnel' THEN p.nom
           END as nom,
           CASE 
               WHEN s.type_employe = 'enseignant' THEN e.prenom
               WHEN s.type_employe = 'personnel' THEN p.prenom
           END as prenom,
           CASE 
               WHEN s.type_employe = 'enseignant' THEN e.actif
               WHEN s.type_employe = 'personnel' THEN p.actif
           END as actif
    FROM salaires s
    LEFT JOIN enseignants e ON s.type_employe = 'enseignant' AND s.id_utilisateur = e.id_enseignant
    LEFT JOIN personnel_administratif p ON s.type_employe = 'personnel' AND s.id_utilisateur = p.id_personnel
    WHERE (s.synchronise_vers_liste = 0 OR s.synchronise_vers_liste IS NULL)
    ORDER BY s.annee DESC, s.mois DESC, s.id_salaire DESC
");
$stmt->execute();
$salaires_non_sync = $stmt->fetchAll();

$mois_fr = [
    1 => 'Janvier', 2 => 'Février', 3 => 'Mars', 4 => 'Avril',
    5 => 'Mai', 6 => 'Juin', 7 => 'Juillet', 8 => 'Août',
    9 => 'Septembre', 10 => 'Octobre', 11 => 'Novembre', 12 => 'Décembre'
];
?>
<!DOCTYPE html>
<html lang="fr">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Synchronisation des salaires - CSHA</title>
    <link href="https://cdnjs.cloudflare.com/ajax/libs/bootstrap/5.3.0/css/bootstrap.min.css" rel="stylesheet">
    <link href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.0/css/all.min.css" rel="stylesheet">
    <style>
        body { font-family: 'Inter', sans-serif; background: #F8F9FA; padding: 20px; }
        .container { max-width: 1200px; margin: 0 auto; }
        .card { border: none; border-radius: 16px; box-shadow: 0 2px 10px rgba(0,0,0,0.04); margin-bottom: 20px; }
        .card-header { background: white; border-bottom: 1px solid #e9ecef; padding: 16px 24px; font-weight: 700; }
        .btn-primary { background: #4A6CF7; border: none; }
        .btn-primary:hover { background: #3B5DE7; }
        .btn-success { background: #48BB78; border: none; }
        .btn-success:hover { background: #38A169; }
        .btn-danger { background: #FC8181; border: none; }
        .btn-danger:hover { background: #DC3545; }
        .badge-en-attente { background: #FEE2E2; color: #991B1B; }
        .badge-synced { background: #D1FAE5; color: #065F46; }
        .table th { background: #F8FAFC; }
        .employe-inexistant { background: #FEE2E2 !important; }
        .employe-inexistant td { color: #991B1B; }
        .btn-sync-disabled { opacity: 0.5; cursor: not-allowed; pointer-events: none; }
    </style>
</head>
<body>
    <div class="container">
        <div class="d-flex justify-content-between align-items-center mb-4">
            <h2><i class="fas fa-sync text-primary"></i> Synchronisation des salaires</h2>
            <a href="admin_salaire.php" class="btn btn-secondary">
                <i class="fas fa-arrow-left"></i> Retour aux salaires
            </a>
        </div>
        
        <?php if($message): ?>
            <div class="alert alert-<?= $message_type ?>"><?= $message ?></div>
        <?php endif; ?>
        
        <div class="alert alert-info">
            <i class="fas fa-info-circle"></i>
            <strong>Information :</strong> Cette page permet de synchroniser les salaires saisis manuellement vers le système de fiches de paie.
            Une fois synchronisés, les salaires apparaîtront dans les fiches de paie.
        </div>
        
        <div class="card">
            <div class="card-header">
                <div class="d-flex justify-content-between align-items-center">
                    <span><i class="fas fa-list"></i> Salaires à synchroniser</span>
                    <span class="badge bg-primary"><?= count($salaires_non_sync) ?></span>
                </div>
            </div>
            <div class="card-body p-0">
                <div class="table-responsive">
                    <table class="table table-hover mb-0">
                        <thead>
                            <tr>
                                <th>Employé</th>
                                <th>Type</th>
                                <th>Période</th>
                                <th>Montant</th>
                                <th>Salaire net</th>
                                <th>Statut</th>
                                <th>Action</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php if(empty($salaires_non_sync)): ?>
                                <tr>
                                    <td colspan="7" class="text-center py-4">
                                        <i class="fas fa-check-circle fa-3x text-success"></i>
                                        <p class="mt-2">Tous les salaires sont synchronisés !</p>
                                    </td>
                                </tr>
                            <?php else: ?>
                                <?php foreach($salaires_non_sync as $s): 
                                    $employe_existe = !empty($s['nom']) && !empty($s['prenom']) && $s['actif'] == 1;
                                    $nom_complet = $employe_existe ? $s['prenom'] . ' ' . $s['nom'] : '⚠️ Employé inexistant (ID: ' . $s['id_utilisateur'] . ')';
                                    $row_class = $employe_existe ? '' : 'employe-inexistant';
                                    $btn_disabled = $employe_existe ? '' : 'btn-sync-disabled';
                                ?>
                                <tr class="<?= $row_class ?>">
                                    <td>
                                        <strong><?= htmlspecialchars($nom_complet) ?></strong>
                                        <?php if(!$employe_existe): ?>
                                            <br><span style="font-size: 10px; color: #991B1B;">Employé non trouvé ou inactif</span>
                                        <?php endif; ?>
                                    </td>
                                    <td>
                                        <span class="badge <?= $s['type_employe'] === 'enseignant' ? 'bg-info' : 'bg-success' ?>">
                                            <?= $s['type_employe'] === 'enseignant' ? 'Enseignant' : 'Personnel' ?>
                                        </span>
                                    </td>
                                    <td><?= ($mois_fr[$s['mois']] ?? $s['mois']) . ' ' . $s['annee'] ?></td>
                                    <td><?= number_format($s['montant'], 0, ',', ' ') ?> FCFA</td>
                                    <td><strong><?= number_format($s['salaire_net'], 0, ',', ' ') ?> FCFA</strong></td>
                                    <td>
                                        <span class="badge <?= $s['statut'] === 'PAYE' ? 'bg-success' : ($s['statut'] === 'PARTIEL' ? 'bg-warning' : 'bg-danger') ?>">
                                            <?= $s['statut'] === 'PAYE' ? 'Payé' : ($s['statut'] === 'PARTIEL' ? 'Partiel' : 'En attente') ?>
                                        </span>
                                    </td>
                                    <td>
                                        <?php if($employe_existe): ?>
                                            <form method="POST" class="d-inline">
                                                <input type="hidden" name="action" value="sync">
                                                <input type="hidden" name="id_salaire" value="<?= $s['id_salaire'] ?>">
                                                <input type="hidden" name="mois" value="<?= $s['mois'] ?>">
                                                <input type="hidden" name="annee" value="<?= $s['annee'] ?>">
                                                <button type="submit" class="btn btn-sm btn-primary" onclick="return confirm('Synchroniser ce salaire vers les fiches de paie ?')">
                                                    <i class="fas fa-sync"></i> Synchroniser
                                                </button>
                                            </form>
                                        <?php else: ?>
                                            <button class="btn btn-sm btn-danger" title="Employé non trouvé">
                                                <i class="fas fa-exclamation-triangle"></i> Erreur
                                            </button>
                                        <?php endif; ?>
                                    </td>
                                </tr>
                                <?php endforeach; ?>
                            <?php endif; ?>
                        </tbody>
                    </table>
                </div>
            </div>
        </div>
        
        <div class="text-center text-muted mt-4" style="font-size:0.8rem; border-top:1px solid #e9ecef; padding-top:20px;">
            &copy; <?= date('Y') ?> Centre Scolaire Henri Asnath - Tous droits réservés
        </div>
    </div>
</body>
</html>