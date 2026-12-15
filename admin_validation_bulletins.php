<?php
// admin_validation_bulletins.php - Validation des bulletins par DG/DGA
session_start();

if (!isset($_SESSION['user_id'])) {
    header('Location: login.php');
    exit;
}

require_once 'database.php';
require_once 'bulletins_fonctions.php';

/**
 * URL d'affichage d'un bulletin selon son type.
 */
if (!function_exists('url_apercu_bulletin')) {
    function url_apercu_bulletin(array $b): string
    {
        $id_classe = (int)($b['id_classe'] ?? 0);
        $id_eleve = (int)($b['id_eleve'] ?? 0);
        $type = $b['type_bulletin'] ?? '';

        if (in_array($type, ['COMPOSITIONS_MENSUELLES', 'BULLETIN_PRIMAIRE'], true)) {
            return "bulletin_primaire_pdf.php?id_eleve=$id_eleve&id_classe=$id_classe";
        }
        if (in_array($type, ['COMPETENCES', 'BULLETIN_MATERNELLE'], true)) {
            return "bulletin_maternelle_pdf.php?id_eleve=$id_eleve&id_classe=$id_classe";
        }
        return 'visualisation_bulletins.php?id_bulletin=' . (int)($b['id_bulletin'] ?? 0);
    }
}

// ===== VÉRIFICATION DES AUTORISATIONS =====
$type_utilisateur = $_SESSION['type_utilisateur'] ?? '';
$role_nom = $_SESSION['role_nom'] ?? '';
$user_id = (int)$_SESSION['user_id'];

$acces_autorise = false;
$roles_autorises = ['DG', 'DGA'];

if ($type_utilisateur == 'utilisateur') {
    $stmt = $pdo->prepare("
        SELECT r.nom_role 
        FROM utilisateurs u 
        JOIN roles r ON u.id_role = r.id_role 
        WHERE u.id_utilisateur = ?
    ");
    $stmt->execute([$user_id]);
    $role = $stmt->fetch();

    if ($role && in_array($role['nom_role'], $roles_autorises)) {
        $acces_autorise = true;
        $role_nom = $role['nom_role'];
        $_SESSION['role_nom'] = $role_nom;
    }
} elseif ($type_utilisateur == 'personnel') {
    // Au cas où un compte personnel serait aussi autorisé un jour
    $stmt = $pdo->prepare("
        SELECT r.nom_role 
        FROM personnel_administratif p
        LEFT JOIN roles r ON p.id_role = r.id_role
        WHERE p.id_personnel = ? AND p.actif = 1
    ");
    $stmt->execute([$user_id]);
    $role = $stmt->fetch();

    if ($role && in_array($role['nom_role'], $roles_autorises)) {
        $acces_autorise = true;
        $role_nom = $role['nom_role'];
        $_SESSION['role_nom'] = $role_nom;
    }
}

if (!$acces_autorise) {
    header('Location: acces_refuse.php');
    exit;
}

// ===== IDENTIFIANT DU VALIDATEUR (utilisé pour id_validateur + type_validateur) =====
// D'après la config confirmée : DG/DGA est dans `utilisateurs`, type = 'utilisateur',
// et $user_id = utilisateurs.id_utilisateur.
$validateur_id   = $user_id;
$validateur_type = ($type_utilisateur === 'personnel') ? 'personnel' : 'utilisateur';

// ===== S'ASSURER QUE LA COLONNE type_validateur EXISTE =====
try {
    $stmt = $pdo->query("SHOW COLUMNS FROM bulletin_validation LIKE 'type_validateur'");
    if (!$stmt->fetch()) {
        $pdo->exec("ALTER TABLE bulletin_validation ADD COLUMN type_validateur VARCHAR(20) NULL AFTER id_validateur");
    }
} catch (PDOException $e) {
    error_log('[admin_validation_bulletins] Vérif colonne type_validateur : ' . $e->getMessage());
}

// ===== RÉCUPÉRATION DE L'ANNÉE ACTIVE =====
$stmt = $pdo->query("SELECT * FROM annees_scolaires WHERE active = 1 LIMIT 1");
$annee_active = $stmt->fetch();

if (!$annee_active) {
    die("Aucune année scolaire active.");
}

$id_annee = (int)$annee_active['id_annee'];

// ===== TRAITEMENT DES FORMULAIRES =====
$message = '';
$erreur = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action'])) {

    // ---------------------------------------------------------------
    // VALIDER UN BULLETIN
    // ---------------------------------------------------------------
    if ($_POST['action'] === 'valider_bulletin') {
        $id_bulletin = (int)($_POST['id_bulletin'] ?? 0);
        $commentaire = $_POST['commentaire'] ?? '';

        if ($id_bulletin <= 0) {
            $erreur = 'Bulletin invalide.';
        } else {
            try {
                $pdo->beginTransaction();

                // Récupérer les infos du bulletin pour la notification
                $stmt = $pdo->prepare("
                    SELECT b.id_eleve, e.nom as eleve_nom, e.prenom as eleve_prenom,
                           c.libelle as classe_libelle, b.type_bulletin
                    FROM bulletins b
                    JOIN eleves e ON e.id_eleve = b.id_eleve
                    JOIN inscriptions i ON i.id_eleve = e.id_eleve
                    JOIN classes c ON c.id_classe = i.id_classe
                    WHERE b.id_bulletin = ?
                ");
                $stmt->execute([$id_bulletin]);
                $bulletin_info = $stmt->fetch();

                // Mettre à jour le statut de validation
                $stmt = $pdo->prepare("
                    UPDATE bulletin_validation 
                    SET statut_validation = 'VALIDE', 
                        date_validation = NOW(),
                        id_validateur = ?,
                        type_validateur = ?,
                        commentaire_validation = ?
                    WHERE id_bulletin = ?
                ");
                $stmt->execute([$validateur_id, $validateur_type, $commentaire, $id_bulletin]);

                // Mettre à jour le statut du bulletin
                $stmt2 = $pdo->prepare("
                    UPDATE bulletins 
                    SET statut_workflow = 'VALIDE' 
                    WHERE id_bulletin = ?
                ");
                $stmt2->execute([$id_bulletin]);

                // Créer une notification pour le directeur des études
                if ($bulletin_info) {
                    $stmt3 = $pdo->prepare("
                        INSERT INTO notifications_validation_bulletin
                        (id_bulletin, id_eleve, eleve_nom, eleve_prenom, classe_libelle, type_bulletin,
                         date_validation, id_validateur, type_validateur, action_validation)
                        VALUES (?, ?, ?, ?, ?, ?, NOW(), ?, ?, 'VALIDE')
                    ");
                    $stmt3->execute([
                        $id_bulletin,
                        $bulletin_info['id_eleve'],
                        $bulletin_info['eleve_nom'],
                        $bulletin_info['eleve_prenom'],
                        $bulletin_info['classe_libelle'],
                        $bulletin_info['type_bulletin'],
                        $validateur_id,
                        $validateur_type
                    ]);
                }

                $pdo->commit();
                $message = 'Bulletin validé avec succès.';
            } catch (Exception $e) {
                $pdo->rollBack();
                error_log('[admin_validation_bulletins] valider_bulletin : ' . $e->getMessage());
                $erreur = 'Erreur lors de la validation.';
            }
        }
    }

    // ---------------------------------------------------------------
    // REFUSER UN BULLETIN
    // ---------------------------------------------------------------
    if ($_POST['action'] === 'refuser_bulletin') {
        $id_bulletin = (int)($_POST['id_bulletin'] ?? 0);
        $commentaire = $_POST['commentaire'] ?? '';

        if ($id_bulletin <= 0) {
            $erreur = 'Bulletin invalide.';
        } elseif (empty($commentaire)) {
            $erreur = 'Veuillez fournir un commentaire pour expliquer le refus.';
        } else {
            try {
                $pdo->beginTransaction();

                $stmt = $pdo->prepare("
                    UPDATE bulletin_validation 
                    SET statut_validation = 'REFUSE', 
                        date_validation = NOW(),
                        id_validateur = ?,
                        type_validateur = ?,
                        commentaire_validation = ?
                    WHERE id_bulletin = ?
                ");
                $stmt->execute([$validateur_id, $validateur_type, $commentaire, $id_bulletin]);

                $stmt2 = $pdo->prepare("
                    UPDATE bulletins 
                    SET statut_workflow = 'REFUSE' 
                    WHERE id_bulletin = ?
                ");
                $stmt2->execute([$id_bulletin]);

                $pdo->commit();
                $message = 'Bulletin refusé avec succès.';
            } catch (Exception $e) {
                $pdo->rollBack();
                error_log('[admin_validation_bulletins] refuser_bulletin : ' . $e->getMessage());
                $erreur = 'Erreur lors du refus.';
            }
        }
    }

    // ---------------------------------------------------------------
    // VALIDER UN LOT
    // ---------------------------------------------------------------
    if ($_POST['action'] === 'valider_lot') {
        $ids_bulletins = $_POST['ids_bulletins'] ?? [];

        if (empty($ids_bulletins)) {
            $erreur = 'Aucun bulletin sélectionné.';
        } else {
            try {
                $pdo->beginTransaction();

                foreach ($ids_bulletins as $id_bulletin) {
                    $id_bulletin = (int)$id_bulletin;

                    $stmt_info = $pdo->prepare("
                        SELECT b.id_eleve, e.nom as eleve_nom, e.prenom as eleve_prenom,
                               c.libelle as classe_libelle, b.type_bulletin
                        FROM bulletins b
                        JOIN eleves e ON e.id_eleve = b.id_eleve
                        JOIN inscriptions i ON i.id_eleve = e.id_eleve
                        JOIN classes c ON c.id_classe = i.id_classe
                        WHERE b.id_bulletin = ?
                    ");
                    $stmt_info->execute([$id_bulletin]);
                    $bulletin_info = $stmt_info->fetch();

                    $stmt = $pdo->prepare("
                        UPDATE bulletin_validation
                        SET statut_validation = 'VALIDE',
                            date_validation = NOW(),
                            id_validateur = ?,
                            type_validateur = ?
                        WHERE id_bulletin = ?
                    ");
                    $stmt->execute([$validateur_id, $validateur_type, $id_bulletin]);

                    $stmt2 = $pdo->prepare("
                        UPDATE bulletins
                        SET statut_workflow = 'VALIDE'
                        WHERE id_bulletin = ?
                    ");
                    $stmt2->execute([$id_bulletin]);

                    if ($bulletin_info) {
                        $stmt3 = $pdo->prepare("
                            INSERT INTO notifications_validation_bulletin
                            (id_bulletin, id_eleve, eleve_nom, eleve_prenom, classe_libelle, type_bulletin,
                             date_validation, id_validateur, type_validateur, action_validation)
                            VALUES (?, ?, ?, ?, ?, ?, NOW(), ?, ?, 'VALIDE')
                        ");
                        $stmt3->execute([
                            $id_bulletin,
                            $bulletin_info['id_eleve'],
                            $bulletin_info['eleve_nom'],
                            $bulletin_info['eleve_prenom'],
                            $bulletin_info['classe_libelle'],
                            $bulletin_info['type_bulletin'],
                            $validateur_id,
                            $validateur_type
                        ]);
                    }
                }

                $pdo->commit();
                $message = count($ids_bulletins) . ' bulletin(s) validé(s) avec succès.';
            } catch (Exception $e) {
                $pdo->rollBack();
                error_log('[admin_validation_bulletins] valider_lot : ' . $e->getMessage());
                $erreur = 'Erreur lors de la validation en lot.';
            }
        }
    }
}

// ===== RÉCUPÉRATION DES DONNÉES =====
// Classes disponibles
$stmt = $pdo->query("
    SELECT c.id_classe, c.libelle, n.libelle as niveau
    FROM classes c
    JOIN niveaux n ON n.id_niveau = c.id_niveau
    ORDER BY n.libelle, c.libelle
");
$classes = $stmt->fetchAll();

// Filtres
$id_classe_filtre = isset($_GET['id_classe']) ? (int)$_GET['id_classe'] : 0;
$statut_filtre = $_GET['statut'] ?? 'EN_ATTENTE';

// ============================================================
// REQUÊTE PRINCIPALE
// ============================================================
// Résolution du nom du validateur :
//  - On joint UNIQUEMENT la table indiquée par type_validateur
//  - Pour les anciennes lignes (type_validateur NULL), on tente les deux
//    mais on privilégie `utilisateurs` (le cas confirmé pour DG/DGA)
// ============================================================
$sql = "
    SELECT b.id_bulletin, b.statut_workflow, b.date_generation, b.type_bulletin,
           e.id_eleve, e.nom as eleve_nom, e.prenom as eleve_prenom, e.matricule,
           c.id_classe, c.libelle as classe_libelle, n.libelle as niveau_libelle,
           p.libelle as periode_libelle,
           bv.statut_validation, bv.date_validation, bv.commentaire_validation,
           bv.id_validateur, bv.type_validateur,
           COALESCE(u.nom, per.nom) AS validateur_nom,
           COALESCE(u.prenom, per.prenom) AS validateur_prenom
    FROM bulletins b
    JOIN eleves e ON e.id_eleve = b.id_eleve
    JOIN inscriptions i ON i.id_eleve = e.id_eleve AND i.id_annee = ?
    JOIN classes c ON c.id_classe = i.id_classe
    JOIN niveaux n ON n.id_niveau = c.id_niveau
    LEFT JOIN periodes p ON p.id_periode = b.id_periode
    LEFT JOIN bulletin_validation bv ON bv.id_bulletin = b.id_bulletin
    LEFT JOIN utilisateurs u 
        ON (bv.type_validateur = 'utilisateur' OR bv.type_validateur IS NULL)
        AND u.id_utilisateur = bv.id_validateur
    LEFT JOIN personnel_administratif per 
        ON bv.type_validateur = 'personnel'
        AND per.id_personnel = bv.id_validateur
    WHERE e.statut = 'ACTIF'
";

$params = [$id_annee];

if ($id_classe_filtre > 0) {
    $sql .= " AND c.id_classe = ?";
    $params[] = $id_classe_filtre;
}

if ($statut_filtre === 'EN_ATTENTE') {
    $sql .= " AND bv.statut_validation = 'EN_ATTENTE'";
} elseif ($statut_filtre === 'VALIDE') {
    $sql .= " AND bv.statut_validation = 'VALIDE'";
} elseif ($statut_filtre === 'REFUSE') {
    $sql .= " AND bv.statut_validation = 'REFUSE'";
}

$sql .= " ORDER BY b.date_generation DESC, e.nom, e.prenom";

$stmt = $pdo->prepare($sql);
$stmt->execute($params);
$bulletins = $stmt->fetchAll();

// ============================================================
// FALLBACK : si la jointure utilisateurs renvoie NULL pour un validateur
// dont on sait qu'il est dans utilisateurs (type_validateur = 'utilisateur'),
// on va chercher le nom directement.
// ============================================================
foreach ($bulletins as &$b) {
    if (
        empty($b['validateur_nom'])
        && !empty($b['id_validateur'])
        && ($b['type_validateur'] === 'utilisateur' || $b['type_validateur'] === null)
    ) {
        $stmtU = $pdo->prepare("SELECT nom, prenom FROM utilisateurs WHERE id_utilisateur = ? LIMIT 1");
        $stmtU->execute([(int)$b['id_validateur']]);
        $u = $stmtU->fetch();
        if ($u) {
            $b['validateur_nom']    = $u['nom'];
            $b['validateur_prenom'] = $u['prenom'];
        }
    }
}
unset($b);

// Données pour l'aperçu intégré
$bulletins_js = [];
foreach ($bulletins as $b) {
    $info = '';
    if (in_array($b['statut_validation'], ['VALIDE', 'REFUSE'], true)) {
        $info = $b['statut_validation'] === 'VALIDE' ? 'Validé' : 'Refusé';
        if (!empty($b['validateur_nom'])) {
            $info .= ' par ' . trim($b['validateur_prenom'] . ' ' . $b['validateur_nom']);
        }
        if (!empty($b['date_validation'])) {
            $info .= ' le ' . date('d/m/Y H:i', strtotime($b['date_validation']));
        }
        if (!empty($b['commentaire_validation'])) {
            $info .= ' — « ' . $b['commentaire_validation'] . ' »';
        }
    }

    $bulletins_js[] = [
        'id'      => (int)$b['id_bulletin'],
        'url'     => url_apercu_bulletin($b),
        'eleve'   => trim($b['eleve_prenom'] . ' ' . $b['eleve_nom']),
        'classe'  => (string)$b['classe_libelle'],
        'type'    => (string)$b['type_bulletin'],
        'periode' => (string)($b['periode_libelle'] ?? 'Annuel'),
        'statut'  => (string)$b['statut_validation'],
        'info'    => $info,
    ];
}
$bulletins_json = json_encode(
    $bulletins_js,
    JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE
) ?: '[]';

// Statistiques
$stmt = $pdo->prepare("
    SELECT 
        COUNT(CASE WHEN bv.statut_validation = 'EN_ATTENTE' THEN 1 END) as en_attente,
        COUNT(CASE WHEN bv.statut_validation = 'VALIDE' THEN 1 END) as valides,
        COUNT(CASE WHEN bv.statut_validation = 'REFUSE' THEN 1 END) as refuses
    FROM bulletins b
    JOIN inscriptions i ON i.id_eleve = b.id_eleve AND i.id_annee = ?
    JOIN bulletin_validation bv ON bv.id_bulletin = b.id_bulletin
");
$stmt->execute([$id_annee]);
$stats = $stmt->fetch();

// Messages non lus
$stmt = $pdo->prepare("SELECT COUNT(*) as total FROM messages WHERE id_destinataire = ? AND lu = 0");
$stmt->execute([$_SESSION['user_id']]);
$non_lus = $stmt->fetch()['total'] ?? 0;

// Récupérer les infos de l'utilisateur (pour la sidebar)
if($type_utilisateur == 'utilisateur') {
    $stmt = $pdo->prepare("SELECT * FROM utilisateurs WHERE id_utilisateur = ?");
    $stmt->execute([$user_id]);
    $user = $stmt->fetch();
} else {
    $stmt = $pdo->prepare("SELECT * FROM personnel_administratif WHERE id_personnel = ?");
    $stmt->execute([$user_id]);
    $user = $stmt->fetch();
}

$user_prenom = $user['prenom'] ?? $_SESSION['prenom'] ?? 'Utilisateur';
$user_nom = $user['nom'] ?? $_SESSION['nom'] ?? '';
$user_initiales = strtoupper(substr($user_prenom, 0, 1) . substr($user_nom, 0, 1));
?>
<!DOCTYPE html>
<html lang="fr">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Validation des Bulletins - DG/DGA</title>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet">
    <link href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.5.1/css/all.min.css" rel="stylesheet">
    <link href="https://fonts.googleapis.com/css2?family=Playfair+Display:wght@700;900&family=Inter:wght@300;400;500;600;700;800&display=swap" rel="stylesheet">
    <style>
        :root {
            --primary: #D4AF37;
            --primary-dark: #B8941F;
            --navy: #0A2540;
            --navy-light: #051A2E;
            --success: #10B981;
            --danger: #EF4444;
            --warning: #F59E0B;
        }
        body { font-family: 'Inter', sans-serif; background: #F1F5F9; color: #1e293b; }
        .fw-black { font-weight: 900 !important; }
        .sidebar { 
            width: 260px; 
            background: linear-gradient(180deg, #0A2540 0%, #051A2E 100%);
            min-height: 100vh;
        }
        .main-content { margin-left: 260px; }
        @media(max-width: 991px) { .main-content { margin-left: 0; } }
        
        .card-custom {
            background: white;
            border-radius: 16px;
            box-shadow: 0 2px 10px rgba(0,0,0,0.04);
            border: none;
        }
        
        .stat-card {
            background: white;
            border-radius: 12px;
            padding: 20px;
            box-shadow: 0 2px 8px rgba(0,0,0,0.04);
            border-left: 4px solid var(--primary);
        }
        
        .stat-card .value {
            font-size: 2rem;
            font-weight: 700;
            color: var(--navy);
        }
        
        .stat-card .label {
            font-size: 0.85rem;
            color: #64748B;
            font-weight: 600;
            text-transform: uppercase;
        }
        
        .badge-status {
            padding: 6px 12px;
            border-radius: 8px;
            font-size: 0.75rem;
            font-weight: 600;
        }
        
        .badge-en-attente { background: #FEF3C7; color: #92400E; }
        .badge-valide { background: #DCFCE7; color: #166534; }
        .badge-refuse { background: #FEE2E2; color: #991B1B; }
        
        .btn-action {
            padding: 6px 12px;
            border-radius: 8px;
            font-size: 0.85rem;
            font-weight: 600;
        }
        
        .table-custom th {
            background: #F8FAFC;
            color: #64748B;
            font-weight: 600;
            font-size: 0.8rem;
            text-transform: uppercase;
            padding: 12px;
        }
        
        .table-custom td {
            padding: 12px;
            vertical-align: middle;
        }

        #apercuFrame {
            display: block;
            width: 100%;
            height: 68vh;
            min-height: 420px;
            border: 0;
            background: #fff;
        }
        @media (max-width: 991px) { #apercuFrame { height: calc(100vh - 330px); } }
    </style>
</head>
<body>
<div class="d-flex">
    <!-- Sidebar -->
    <aside class="sidebar d-none d-lg-flex flex-column text-white position-fixed">
        <div class="p-4 border-bottom border-white border-opacity-10">
            <div class="d-flex align-items-center gap-2">
                <div class="d-flex align-items-center justify-content-center rounded-3"
                     style="width: 44px; height: 44px; background: linear-gradient(135deg, #D4AF37 0%, #B8941F 100%);">
                    <i class="fas fa-graduation-cap" style="color: #0A2540; font-size: 1.1rem;"></i>
                </div>
                <div class="lh-1">
                    <span class="d-block fw-black text-white" style="font-family: 'Playfair Display', serif; font-size: 1.05rem;">
                        Henri Asnath
                    </span>
                    <span class="d-block text-uppercase fw-bold" style="color: #D4AF37; font-size: 0.55rem; letter-spacing: 0.2em;">
                        Centre Scolaire
                    </span>
                </div>
            </div>
        </div>

        <div class="p-3 border-bottom border-white border-opacity-10">
            <div class="d-flex align-items-center gap-2 p-2 rounded-3 bg-white bg-opacity-10">
                <div class="d-flex align-items-center justify-content-center rounded-circle fw-bold"
                     style="width: 38px; height: 38px; background: rgba(212, 175, 55, 0.2); color: #D4AF37;">
                    <?= htmlspecialchars($user_initiales) ?>
                </div>
                <div class="flex-grow-1">
                    <p class="mb-0 fw-semibold text-white text-truncate" style="font-size: 0.85rem;">
                        <?= htmlspecialchars($user_prenom . ' ' . $user_nom) ?>
                    </p>
                    <span class="badge rounded-pill fw-bold text-uppercase"
                          style="background: rgba(212, 175, 55, 0.2); color: #E8C860; font-size: 0.55rem;">
                        <?= htmlspecialchars(str_replace('_', ' ', $role_nom)) ?>
                    </span>
                </div>
            </div>
        </div>

        <nav class="flex-grow-1 p-3 overflow-auto">
            <p class="text-uppercase fw-bold mb-2 px-2 mt-2" style="color: rgba(212, 175, 55, 0.7); font-size: 0.65rem; letter-spacing: 0.15em;">
                Menu principal
            </p>
            <a href="admin_dg.php" class="d-flex align-items-center gap-2 px-3 py-2 rounded-3 mb-1 text-decoration-none fw-medium" style="color: rgba(255,255,255,0.65); font-size: 0.875rem;">
                <i class="fas fa-home" style="width: 20px; text-align: center;"></i> Tableau de bord
            </a>
            
            <p class="text-uppercase fw-bold mb-2 px-2 mt-4" style="color: rgba(212, 175, 55, 0.7); font-size: 0.65rem; letter-spacing: 0.15em;">
                Bulletins
            </p>
            <a href="admin_validation_bulletins.php" class="d-flex align-items-center gap-2 px-3 py-2 rounded-3 mb-1 text-decoration-none fw-medium" style="background: rgba(212, 175, 55, 0.15); color: #D4AF37; border-left: 3px solid #D4AF37; font-size: 0.875rem;">
                <i class="fas fa-check-circle" style="width: 20px; text-align: center;"></i> Validation Bulletins
            </a>
            <a href="admin_envoi_bulletins.php" class="d-flex align-items-center gap-2 px-3 py-2 rounded-3 mb-1 text-decoration-none fw-medium" style="color: rgba(255,255,255,0.65); font-size: 0.875rem;">
                <i class="fas fa-paper-plane" style="width: 20px; text-align: center;"></i> Envoi Bulletins
            </a>
            
            <p class="text-uppercase fw-bold mb-2 px-2 mt-4" style="color: rgba(212, 175, 55, 0.7); font-size: 0.65rem; letter-spacing: 0.15em;">
                Communication
            </p>
            <a href="admin_messagerie.php" class="d-flex align-items-center gap-2 px-3 py-2 rounded-3 mb-1 text-decoration-none fw-medium" style="color: rgba(255,255,255,0.65); font-size: 0.875rem;">
                <i class="fas fa-envelope" style="width: 20px; text-align: center;"></i>
                <span class="flex-grow-1">Messagerie</span>
                <?php if($non_lus > 0): ?>
                    <span class="badge rounded-pill" style="background: #DC2626; color: white; font-size: 0.65rem;"><?= (int)$non_lus ?></span>
                <?php endif; ?>
            </a>
        </nav>

        <div class="p-3 border-top border-white border-opacity-10">
            <a href="logout.php" class="d-flex align-items-center gap-2 px-3 py-2 rounded-3 text-decoration-none fw-medium" style="color: #FCA5A5; font-size: 0.875rem;">
                <i class="fas fa-sign-out-alt" style="width: 20px; text-align: center;"></i> Déconnexion
            </a>
        </div>
    </aside>

    <!-- Main Content -->
    <main class="main-content flex-grow-1" style="min-width: 0;">
        <div class="p-3 p-lg-4">
            <div class="d-flex justify-content-between align-items-center flex-wrap gap-3 mb-4">
                <div class="d-flex align-items-center gap-3">
                    <div>
                        <h4 class="fw-black mb-1" style="font-family: 'Playfair Display', serif; color: #0A2540;">
                            <i class="fas fa-check-circle me-2" style="color: #D4AF37;"></i> Validation des Bulletins
                        </h4>
                        <p class="text-secondary small mb-0">
                            <i class="fas fa-calendar-alt me-1" style="color: #D4AF37;"></i>
                            <?= htmlspecialchars($annee_active['libelle']) ?>
                        </p>
                    </div>
                </div>
            </div>

            <?php if($message): ?>
            <div class="alert alert-success border-0 rounded-4 mb-4">
                <i class="fas fa-check-circle me-2"></i><?= htmlspecialchars($message) ?>
            </div>
            <?php endif; ?>

            <?php if($erreur): ?>
            <div class="alert alert-danger border-0 rounded-4 mb-4">
                <i class="fas fa-exclamation-circle me-2"></i><?= htmlspecialchars($erreur) ?>
            </div>
            <?php endif; ?>

            <!-- Statistiques -->
            <div class="row g-3 mb-4">
                <div class="col-md-4">
                    <div class="stat-card">
                        <div class="value"><?= (int)($stats['en_attente'] ?? 0) ?></div>
                        <div class="label">En attente</div>
                    </div>
                </div>
                <div class="col-md-4">
                    <div class="stat-card" style="border-left-color: var(--success);">
                        <div class="value"><?= (int)($stats['valides'] ?? 0) ?></div>
                        <div class="label">Validés</div>
                    </div>
                </div>
                <div class="col-md-4">
                    <div class="stat-card" style="border-left-color: var(--danger);">
                        <div class="value"><?= (int)($stats['refuses'] ?? 0) ?></div>
                        <div class="label">Refusés</div>
                    </div>
                </div>
            </div>

            <!-- Filtres -->
            <div class="card-custom p-4 mb-4">
                <form method="GET" class="row g-3">
                    <div class="col-md-4">
                        <label class="form-label fw-semibold" style="font-size: 0.9rem;">Classe</label>
                        <select name="id_classe" class="form-select">
                            <option value="">Toutes les classes</option>
                            <?php foreach($classes as $classe): ?>
                            <option value="<?= $classe['id_classe'] ?>" <?= $id_classe_filtre == $classe['id_classe'] ? 'selected' : '' ?>>
                                <?= htmlspecialchars($classe['libelle']) ?> (<?= htmlspecialchars($classe['niveau']) ?>)
                            </option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div class="col-md-4">
                        <label class="form-label fw-semibold" style="font-size: 0.9rem;">Statut</label>
                        <select name="statut" class="form-select">
                            <option value="EN_ATTENTE" <?= $statut_filtre === 'EN_ATTENTE' ? 'selected' : '' ?>>En attente</option>
                            <option value="VALIDE" <?= $statut_filtre === 'VALIDE' ? 'selected' : '' ?>>Validés</option>
                            <option value="REFUSE" <?= $statut_filtre === 'REFUSE' ? 'selected' : '' ?>>Refusés</option>
                        </select>
                    </div>
                    <div class="col-md-4 d-flex align-items-end">
                        <button type="submit" class="btn btn-primary w-100" style="background: var(--primary); border: none;">
                            <i class="fas fa-filter me-2"></i>Filtrer
                        </button>
                    </div>
                </form>
            </div>

            <!-- Liste des bulletins -->
            <div class="card-custom p-4">
                <?php if($statut_filtre === 'EN_ATTENTE' && !empty($bulletins)): ?>
                <div class="mb-3">
                    <button onclick="validerSelection()" class="btn btn-success" style="background: var(--success); border: none;">
                        <i class="fas fa-check-double me-2"></i>Valider la sélection
                    </button>
                </div>
                <?php endif; ?>
                
                <div class="table-responsive">
                    <table class="table table-custom">
                        <thead>
                            <tr>
                                <?php if($statut_filtre === 'EN_ATTENTE'): ?>
                                <th style="width: 40px;"><input type="checkbox" id="selectAll" onchange="toggleAll()"></th>
                                <?php endif; ?>
                                <th>Élève</th>
                                <th>Classe</th>
                                <th>Type bulletin</th>
                                <th>Période</th>
                                <th>Date génération</th>
                                <th>Statut</th>
                                <th>Validateur</th>
                                <th>Actions</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php foreach($bulletins as $i => $bulletin): ?>
                            <tr>
                                <?php if($statut_filtre === 'EN_ATTENTE'): ?>
                                <td><input type="checkbox" class="chk-bulletin" value="<?= (int)$bulletin['id_bulletin'] ?>"></td>
                                <?php endif; ?>
                                <td>
                                    <div class="fw-semibold"><?= htmlspecialchars($bulletin['eleve_prenom'] . ' ' . $bulletin['eleve_nom']) ?></div>
                                    <div class="text-muted small"><?= htmlspecialchars($bulletin['matricule']) ?></div>
                                </td>
                                <td><?= htmlspecialchars($bulletin['classe_libelle']) ?></td>
                                <td><?= htmlspecialchars($bulletin['type_bulletin']) ?></td>
                                <td><?= htmlspecialchars($bulletin['periode_libelle'] ?? 'Annuel') ?></td>
                                <td><?= date('d/m/Y H:i', strtotime($bulletin['date_generation'])) ?></td>
                                <td>
                                    <?php if($bulletin['statut_validation'] === 'EN_ATTENTE'): ?>
                                        <span class="badge-status badge-en-attente">En attente</span>
                                    <?php elseif($bulletin['statut_validation'] === 'VALIDE'): ?>
                                        <span class="badge-status badge-valide">Validé</span>
                                    <?php elseif($bulletin['statut_validation'] === 'REFUSE'): ?>
                                        <span class="badge-status badge-refuse">Refusé</span>
                                    <?php endif; ?>
                                </td>
                                <td>
                                    <?php if($bulletin['validateur_nom']): ?>
                                        <?= htmlspecialchars($bulletin['validateur_prenom'] . ' ' . $bulletin['validateur_nom']) ?>
                                    <?php else: ?>
                                        <span class="text-muted">—</span>
                                    <?php endif; ?>
                                </td>
                                <td>
                                    <button type="button" onclick="apercuBulletin(<?= (int)$i ?>)" class="btn btn-action btn-info" style="background: #3B82F6; border: none;" title="Voir le bulletin">
                                        <i class="fas fa-eye"></i>
                                    </button>
                                    
                                    <?php if($bulletin['statut_validation'] === 'EN_ATTENTE'): ?>
                                    <button onclick="validerBulletin(<?= (int)$bulletin['id_bulletin'] ?>)" class="btn btn-action btn-success" style="background: var(--success); border: none;" title="Valider">
                                        <i class="fas fa-check"></i>
                                    </button>
                                    <button onclick="refuserBulletin(<?= (int)$bulletin['id_bulletin'] ?>)" class="btn btn-action btn-danger" style="background: var(--danger); border: none;" title="Refuser">
                                        <i class="fas fa-times"></i>
                                    </button>
                                    <?php elseif($bulletin['commentaire_validation']): ?>
                                    <button onclick="voirCommentaire(<?= htmlspecialchars(json_encode($bulletin['commentaire_validation'])) ?>)" class="btn btn-action btn-warning" style="background: var(--warning); border: none;" title="Voir le commentaire">
                                        <i class="fas fa-comment"></i>
                                    </button>
                                    <?php endif; ?>
                                </td>
                            </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
                
                <?php if(empty($bulletins)): ?>
                <div class="text-center py-5 text-muted">
                    <i class="fas fa-inbox fa-3x mb-3" style="color: #CBD5E1;"></i>
                    <p>Aucun bulletin trouvé pour les critères sélectionnés.</p>
                </div>
                <?php endif; ?>
            </div>
        </div>
    </main>
</div>

<!-- Modal Aperçu du bulletin -->
<div class="modal fade" id="modalApercu" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog modal-xl modal-dialog-centered modal-fullscreen-lg-down">
        <div class="modal-content border-0 rounded-4 overflow-hidden">
            <div class="modal-header">
                <div style="min-width: 0;">
                    <h5 class="modal-title mb-0" id="apercuTitre">Aperçu du bulletin</h5>
                    <small class="text-muted" id="apercuSousTitre"></small>
                </div>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Fermer"></button>
            </div>

            <div id="apercuAlerte" class="alert alert-warning rounded-0 border-0 small mb-0 d-none"></div>

            <div class="modal-body p-0 position-relative" style="background: #E2E8F0;">
                <div id="apercuLoader" class="position-absolute top-50 start-50 translate-middle text-secondary small">
                    <span class="spinner-border spinner-border-sm me-2"></span>Chargement du bulletin…
                </div>
                <iframe id="apercuFrame" title="Aperçu du bulletin"></iframe>
            </div>

            <form method="POST">
                <div class="modal-footer flex-column align-items-stretch gap-2">
                    <input type="hidden" name="id_bulletin" id="apercuIdBulletin">

                    <div id="apercuInfo" class="small text-muted d-none"></div>

                    <div id="apercuDecision" class="d-none">
                        <label for="apercuCommentaire" class="form-label small fw-semibold mb-1">
                            Commentaire <span class="text-muted fw-normal">(optionnel pour valider, obligatoire pour refuser)</span>
                        </label>
                        <textarea name="commentaire" id="apercuCommentaire" class="form-control" rows="2"></textarea>
                    </div>

                    <div class="d-flex flex-wrap justify-content-between align-items-center gap-2">
                        <div class="d-flex gap-2">
                            <button type="button" class="btn btn-outline-secondary btn-sm" id="apercuPrec" onclick="apercuBulletin(indexCourant - 1)">
                                <i class="fas fa-chevron-left me-1"></i>Précédent
                            </button>
                            <button type="button" class="btn btn-outline-secondary btn-sm" id="apercuSuiv" onclick="apercuBulletin(indexCourant + 1)">
                                Suivant<i class="fas fa-chevron-right ms-1"></i>
                            </button>
                        </div>
                        <div class="d-flex flex-wrap gap-2">
                            <a href="#" id="apercuOuvrir" target="_blank" rel="noopener" class="btn btn-outline-primary btn-sm">
                                <i class="fas fa-up-right-from-square me-1"></i>Ouvrir dans un onglet
                            </a>
                            <span id="apercuBoutons" class="d-none d-flex gap-2">
                                <button type="submit" name="action" value="refuser_bulletin" class="btn btn-danger btn-sm"
                                        style="background: var(--danger); border: none;"
                                        onclick="document.getElementById('apercuCommentaire').required = true;">
                                    <i class="fas fa-times me-1"></i>Refuser
                                </button>
                                <button type="submit" name="action" value="valider_bulletin" class="btn btn-success btn-sm"
                                        style="background: var(--success); border: none;"
                                        onclick="document.getElementById('apercuCommentaire').required = false;">
                                    <i class="fas fa-check me-1"></i>Valider
                                </button>
                            </span>
                        </div>
                    </div>
                </div>
            </form>
        </div>
    </div>
</div>

<!-- Modal Validation -->
<div class="modal fade" id="modalValidation" tabindex="-1">
    <div class="modal-dialog">
        <div class="modal-content">
            <div class="modal-header">
                <h5 class="modal-title">Valider le bulletin</h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
            </div>
            <form method="POST">
                <div class="modal-body">
                    <input type="hidden" name="action" value="valider_bulletin">
                    <input type="hidden" name="id_bulletin" id="modalIdBulletin">
                    <div class="mb-3">
                        <label class="form-label">Commentaire (optionnel)</label>
                        <textarea name="commentaire" class="form-control" rows="3"></textarea>
                    </div>
                </div>
                <div class="modal-footer">
                    <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Annuler</button>
                    <button type="submit" class="btn btn-success">Valider</button>
                </div>
            </form>
        </div>
    </div>
</div>

<!-- Modal Refus -->
<div class="modal fade" id="modalRefus" tabindex="-1">
    <div class="modal-dialog">
        <div class="modal-content">
            <div class="modal-header">
                <h5 class="modal-title">Refuser le bulletin</h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
            </div>
            <form method="POST">
                <div class="modal-body">
                    <input type="hidden" name="action" value="refuser_bulletin">
                    <input type="hidden" name="id_bulletin" id="modalIdBulletinRefus">
                    <div class="mb-3">
                        <label class="form-label">Commentaire <span class="text-danger">*</span></label>
                        <textarea name="commentaire" class="form-control" rows="3" required></textarea>
                        <small class="text-muted">Veuillez expliquer la raison du refus.</small>
                    </div>
                </div>
                <div class="modal-footer">
                    <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Annuler</button>
                    <button type="submit" class="btn btn-danger">Refuser</button>
                </div>
            </form>
        </div>
    </div>
</div>

<!-- Modal Commentaire -->
<div class="modal fade" id="modalCommentaire" tabindex="-1">
    <div class="modal-dialog">
        <div class="modal-content">
            <div class="modal-header">
                <h5 class="modal-title">Commentaire de validation</h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
            </div>
            <div class="modal-body">
                <p id="modalCommentaireText"></p>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Fermer</button>
            </div>
        </div>
    </div>
</div>

<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/js/bootstrap.bundle.min.js"></script>
<script>
const BULLETINS = <?= $bulletins_json ?>;
let indexCourant = -1;

const modalApercuEl = document.getElementById('modalApercu');
const modalApercu = new bootstrap.Modal(modalApercuEl);
const apercuFrame = document.getElementById('apercuFrame');
const apercuLoader = document.getElementById('apercuLoader');
const apercuAlerte = document.getElementById('apercuAlerte');

function apercuBulletin(i) {
    if (i < 0 || i >= BULLETINS.length) return;
    indexCourant = i;
    const b = BULLETINS[i];

    document.getElementById('apercuTitre').textContent = b.eleve + ' — ' + b.classe;
    document.getElementById('apercuSousTitre').textContent =
        [b.type, b.periode].filter(Boolean).join(' · ') + '  (' + (i + 1) + '/' + BULLETINS.length + ')';
    document.getElementById('apercuIdBulletin').value = b.id;
    document.getElementById('apercuOuvrir').href = b.url;
    document.getElementById('apercuCommentaire').value = '';
    document.getElementById('apercuCommentaire').required = false;

    const enAttente = b.statut === 'EN_ATTENTE';
    document.getElementById('apercuDecision').classList.toggle('d-none', !enAttente);
    document.getElementById('apercuBoutons').classList.toggle('d-none', !enAttente);

    const info = document.getElementById('apercuInfo');
    info.textContent = b.info || '';
    info.classList.toggle('d-none', !b.info);

    document.getElementById('apercuPrec').disabled = (i === 0);
    document.getElementById('apercuSuiv').disabled = (i === BULLETINS.length - 1);

    apercuAlerte.classList.add('d-none');
    apercuLoader.classList.remove('d-none');
    apercuFrame.src = b.url;

    modalApercu.show();
}

apercuFrame.addEventListener('load', function () {
    apercuLoader.classList.add('d-none');
    if (indexCourant < 0) return;

    try {
        const attendu = new URL(BULLETINS[indexCourant].url, window.location.href).pathname;
        const reel = apercuFrame.contentWindow.location.pathname;
        if (reel && reel !== 'blank' && reel !== attendu) {
            apercuAlerte.textContent =
                'Le bulletin ne s\'est pas affiché : la page a redirigé vers « ' + reel.split('/').pop() + ' ». ' +
                'Cette page de consultation n\'est peut-être pas accessible pour votre rôle.';
            apercuAlerte.classList.remove('d-none');
        }
    } catch (e) { /* contenu non lisible */ }
});

modalApercuEl.addEventListener('hidden.bs.modal', function () {
    indexCourant = -1;
    apercuFrame.src = 'about:blank';
});

function validerBulletin(idBulletin) {
    document.getElementById('modalIdBulletin').value = idBulletin;
    new bootstrap.Modal(document.getElementById('modalValidation')).show();
}

function refuserBulletin(idBulletin) {
    document.getElementById('modalIdBulletinRefus').value = idBulletin;
    new bootstrap.Modal(document.getElementById('modalRefus')).show();
}

function voirCommentaire(commentaire) {
    document.getElementById('modalCommentaireText').textContent = commentaire;
    new bootstrap.Modal(document.getElementById('modalCommentaire')).show();
}

function toggleAll() {
    const selectAll = document.getElementById('selectAll');
    document.querySelectorAll('.chk-bulletin').forEach(chk => chk.checked = selectAll.checked);
}

function validerSelection() {
    const selected = Array.from(document.querySelectorAll('.chk-bulletin:checked')).map(chk => chk.value);
    if (selected.length === 0) {
        alert('Veuillez sélectionner au moins un bulletin.');
        return;
    }
    
    const form = document.createElement('form');
    form.method = 'POST';
    form.innerHTML = `
        <input type="hidden" name="action" value="valider_lot">
        ${selected.map(id => `<input type="hidden" name="ids_bulletins[]" value="${id}">`).join('')}
    `;
    document.body.appendChild(form);
    form.submit();
}
</script>
</body>
</html>