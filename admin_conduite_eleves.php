<?php
// admin_conduite_eleves.php - Saisie de la conduite par classe / niveau / période
session_start();

if(!isset($_SESSION['user_id'])) {
    header('Location: login.php');
    exit;
}

require_once 'database.php';
require_once 'bulletins_fonctions.php';

// ===== FONCTIONS DE CLASSIFICATION DES NIVEAUX =====
function determinerTypeNiveau($libelle) {
    try {
        return strtolower(detecterCycleParLibelleNiveau((string)$libelle));
    } catch (Exception $e) {
        return 'primaire';
    }
}

function libelleTypeNiveau($libelle) {
    switch (determinerTypeNiveau($libelle)) {
        case 'creche': return 'Crèche';
        case 'prescolaire': return 'Préscolaire';
        case 'college': return 'Collège';
        case 'lycee': return 'Lycée';
        default: return 'Primaire';
    }
}

// ===== CONTRÔLE D'ACCÈS =====
$type_utilisateur = $_SESSION['type_utilisateur'] ?? '';
$role_nom = $_SESSION['role_nom'] ?? '';
$user_id = $_SESSION['user_id'];

$acces_autorise = false;
$roles_autorises = ['DIRECTEUR_ETUDES'];

if($type_utilisateur == 'utilisateur') {
    $stmt = $pdo->prepare("SELECT r.nom_role FROM utilisateurs u JOIN roles r ON u.id_role = r.id_role WHERE u.id_utilisateur = ?");
    $stmt->execute([$user_id]);
    $role = $stmt->fetch();
    if($role && in_array($role['nom_role'], $roles_autorises)) {
        $acces_autorise = true;
        $role_nom = $role['nom_role'];
        $_SESSION['role_nom'] = $role_nom;
    }
} elseif($type_utilisateur == 'personnel') {
    $stmt = $pdo->prepare("SELECT r.nom_role FROM personnel_administratif p LEFT JOIN roles r ON p.id_role = r.id_role WHERE p.id_personnel = ? AND p.actif = 1");
    $stmt->execute([$user_id]);
    $role = $stmt->fetch();
    if($role && in_array($role['nom_role'], $roles_autorises)) {
        $acces_autorise = true;
        $role_nom = $role['nom_role'];
        $_SESSION['role_nom'] = $role_nom;
    }
}

if(!$acces_autorise) {
    header('Location: acces_refuse.php');
    exit;
}

// Infos utilisateur
if($type_utilisateur == 'utilisateur') {
    $stmt = $pdo->prepare("SELECT * FROM utilisateurs WHERE id_utilisateur = ?");
    $stmt->execute([$user_id]);
    $user = $stmt->fetch();
} else {
    $stmt = $pdo->prepare("SELECT * FROM personnel_administratif WHERE id_personnel = ?");
    $stmt->execute([$user_id]);
    $user = $stmt->fetch();
}

// ===== S'ASSURER QUE LA COLONNE conduite EXISTE =====
try {
    $stmt = $pdo->query("SHOW COLUMNS FROM bulletins LIKE 'conduite'");
    if (!$stmt->fetch()) {
        $pdo->exec("ALTER TABLE bulletins ADD COLUMN conduite VARCHAR(50) NULL AFTER rang");
    }
} catch (PDOException $e) {}

// ===== VALEURS POSSIBLES DE CONDUITE =====
const CONDUITES_POSSIBLES = ['Bonne', 'Assez bonne', 'Mauvaise'];

// ===== FONCTIONS PÉRIODES =====
function getPeriodesParTypePourClasse(PDO $pdo, int $id_classe, int $id_annee): array {
    try {
        $cycle = detecterCycleClasse($pdo, $id_classe);
    } catch (Exception $e) {
        return [];
    }

    $frequences = FREQUENCES_DISPONIBLES_PAR_CYCLE[$cycle] ?? ['annuel'];

    $placeholders = implode(',', array_fill(0, count($frequences), '?'));
    $sql = "SELECT id_periode, libelle, type, date_debut, date_fin
            FROM periodes
            WHERE id_annee = ?
              AND type IN ($placeholders)
            ORDER BY FIELD(type, 'mensuel', 'trimestriel', 'annuel'), date_debut ASC";
    $stmt = $pdo->prepare($sql);
    $stmt->execute(array_merge([$id_annee], $frequences));
    $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

    $groupees = [];
    foreach($rows as $r) {
        $groupees[$r['type']][] = $r;
    }
    return $groupees;
}

function trouverPeriodeId(PDO $pdo, int $id_classe, int $id_annee, string $type_periode, $periode_specifique): ?int {
    try {
        $resolue = resoudrePeriode($pdo, $id_annee, $type_periode, $periode_specifique);
        return (int)$resolue['id_periode'];
    } catch (Exception $e) {
        return null;
    }
}

// ===== TRAITEMENT DU FORMULAIRE =====
$message = '';
$erreur = '';

if($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action']) && $_POST['action'] === 'enregistrer_conduite') {
    $id_classe_post       = (int)($_POST['id_classe'] ?? 0);
    $type_periode_post    = trim((string)($_POST['type_periode'] ?? ''));
    $periode_spec_post    = $_POST['periode_specifique'] ?? '';
    $conduites            = $_POST['conduite'] ?? [];

    if($id_classe_post <= 0) {
        $erreur = 'Classe invalide.';
    } elseif(!in_array($type_periode_post, ['mensuel', 'trimestriel', 'annuel'], true)) {
        $erreur = 'Type de période invalide.';
    } elseif(empty($conduites) || !is_array($conduites)) {
        $erreur = 'Aucune conduite à enregistrer.';
    } else {
        $stmt = $pdo->query("SELECT * FROM annees_scolaires WHERE active = 1");
        $annee_active_post = $stmt->fetch();

        if(!$annee_active_post) {
            $erreur = 'Aucune année scolaire active.';
        } else {
            $id_annee = (int)$annee_active_post['id_annee'];

            try {
                $resolue = resoudrePeriode($pdo, $id_annee, $type_periode_post, $periode_spec_post);
            } catch (Exception $e) {
                $resolue = null;
            }

            if(!$resolue) {
                $erreur = 'Période introuvable pour l\'année active. Vérifiez les périodes définies.';
            } else {
                $id_periode = (int)$resolue['id_periode'];
                $enregistrees = 0;

                $pdo->beginTransaction();
                try {
                    foreach($conduites as $id_eleve => $valeur) {
                        $id_eleve = (int)$id_eleve;
                        $valeur = trim((string)$valeur);
                        if($id_eleve <= 0) continue;

                        if($valeur !== '' && !in_array($valeur, CONDUITES_POSSIBLES, true)) {
                            continue;
                        }

                        $stmt = $pdo->prepare("
                            SELECT id_bulletin
                            FROM bulletins
                            WHERE id_eleve = ?
                              AND type_bulletin = ?
                              AND (id_periode <=> ?)
                            LIMIT 1
                        ");
                        $stmt->execute([$id_eleve, $type_periode_post, $id_periode]);
                        $id_bulletin = $stmt->fetchColumn();

                        if($id_bulletin) {
                            enregistrerConduite($pdo, (int)$id_bulletin, $valeur);
                            $enregistrees++;
                        } else {
                            $stmt2 = $pdo->prepare("
                                INSERT INTO bulletins (id_eleve, date_generation, type_bulletin, id_periode, conduite)
                                VALUES (?, NOW(), ?, ?, ?)
                            ");
                            $stmt2->execute([$id_eleve, $type_periode_post, $id_periode, $valeur]);
                            $enregistrees++;
                        }
                    }
                    $pdo->commit();
                    $message = "Conduite enregistrée pour $enregistrees élève(s) sur la période sélectionnée.";
                } catch(Exception $e) {
                    $pdo->rollBack();
                    $erreur = "Erreur lors de l'enregistrement : " . $e->getMessage();
                }
            }
        }
    }
}

// ===== CHARGEMENT DES DONNÉES =====
$stmt = $pdo->query("SELECT * FROM annees_scolaires WHERE active = 1");
$annee_active = $stmt->fetch();
$id_annee_active = $annee_active ? (int)$annee_active['id_annee'] : 0;

$stmt = $pdo->query("
    SELECT c.*, n.libelle AS niveau_libelle, n.id_niveau
    FROM classes c
    LEFT JOIN niveaux n ON c.id_niveau = n.id_niveau
    ORDER BY n.id_niveau, c.libelle
");
$classes = $stmt->fetchAll();

$classes_par_niveau = [];
foreach($classes as $classe) {
    $cle = $classe['niveau_libelle'] ?: 'Niveau non défini';
    if(!isset($classes_par_niveau[$cle])) {
        $classes_par_niveau[$cle] = [];
    }
    $classes_par_niveau[$cle][] = $classe;
}

$eleves_par_classe = [];
if($id_annee_active > 0) {
    $stmt = $pdo->prepare("
        SELECT e.id_eleve, e.nom, e.prenom, e.matricule, i.id_classe
        FROM eleves e
        JOIN inscriptions i ON e.id_eleve = i.id_eleve
        WHERE i.id_annee = ? AND e.statut = 'ACTIF'
        ORDER BY e.nom, e.prenom
    ");
    $stmt->execute([$id_annee_active]);
    foreach($stmt->fetchAll() as $row) {
        $eleves_par_classe[(int)$row['id_classe']][] = $row;
    }
}

$periodes_par_classe = [];
if($id_annee_active > 0) {
    foreach($classes as $classe) {
        $id_cl = (int)$classe['id_classe'];
        $periodes_par_classe[$id_cl] = getPeriodesParTypePourClasse($pdo, $id_cl, $id_annee_active);
    }
}

$conduites_existantes = [];
if($id_annee_active > 0) {
    $stmt = $pdo->prepare("
        SELECT b.id_eleve, b.id_periode, b.conduite
        FROM bulletins b
        LEFT JOIN periodes p ON p.id_periode = b.id_periode
        WHERE (p.id_annee = ? OR b.id_periode IS NULL)
          AND b.conduite IS NOT NULL
          AND b.conduite <> ''
    ");
    $stmt->execute([$id_annee_active]);
    foreach($stmt->fetchAll() as $row) {
        $conduites_existantes[(int)$row['id_eleve']][(int)$row['id_periode']] = $row['conduite'];
    }
}

$total_eleves = 0;
$total_avec_conduite = 0;
foreach($eleves_par_classe as $id_cl => $liste) {
    foreach($liste as $el) {
        $total_eleves++;
        if(!empty($conduites_existantes[(int)$el['id_eleve']])) {
            $total_avec_conduite++;
        }
    }
}

$user_prenom = $user['prenom'] ?? $_SESSION['prenom'] ?? 'Utilisateur';
$user_nom    = $user['nom']    ?? $_SESSION['nom']    ?? '';
$user_initiales = strtoupper(substr($user_prenom, 0, 1) . substr($user_nom, 0, 1));
?>
<!DOCTYPE html>
<html lang="fr">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Conduite des élèves - Directeur des Études</title>

    <!-- ===== BOOTSTRAP 5 ===== -->
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet">

    <!-- ===== FONT AWESOME ===== -->
    <link href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.5.1/css/all.min.css" rel="stylesheet">

    <!-- ===== GOOGLE FONTS ===== -->
    <link href="https://fonts.googleapis.com/css2?family=Playfair+Display:wght@700;900&family=Inter:wght@300;400;500;600;700;800&display=swap" rel="stylesheet">

    <style>
        .fw-black { font-weight: 900 !important; }
        .min-w-0  { min-width: 0 !important; }

        @media (min-width: 992px) { main { margin-left: 260px !important; } }

        /* Badges de type de niveau */
        .badge-niveau-creche      { background: #FCE7F3; color: #9F1239; }
        .badge-niveau-prescolaire { background: #EDE9FE; color: #5B21B6; }
        .badge-niveau-primaire    { background: #DBEAFE; color: #1E40AF; }
        .badge-niveau-college     { background: #DCFCE7; color: #166534; }
        .badge-niveau-lycee       { background: #FEF3C7; color: #92400E; }

        /* Bloc sélection type + période */
        .periode-selector {
            background: #EBF4FF;
            border-radius: 12px;
            padding: 12px 16px;
            margin-bottom: 16px;
            display: flex;
            flex-wrap: wrap;
            align-items: flex-end;
            gap: 12px;
        }
        .periode-selector .champ { display: flex; flex-direction: column; min-width: 180px; }
    </style>
</head>
<body style="font-family: 'Inter', sans-serif; background: #F1F5F9; color: #1e293b;">

<div class="d-flex" style="min-height: 100vh;">

    <!-- ============================================================ -->
    <!-- ===== SIDEBAR MOBILE ===== -->
    <!-- ============================================================ -->
    <div class="offcanvas offcanvas-start text-white d-lg-none" tabindex="-1" id="sidebarMobile"
         style="background: linear-gradient(180deg, #0A2540 0%, #051A2E 100%); width: 280px;">
        <div class="offcanvas-header border-bottom border-white border-opacity-10">
            <div class="d-flex align-items-center gap-2">
                <div class="d-flex align-items-center justify-content-center rounded-3"
                     style="width: 40px; height: 40px; background: linear-gradient(135deg, #D4AF37 0%, #B8941F 100%);">
                    <i class="fas fa-graduation-cap" style="color: #0A2540;"></i>
                </div>
                <div class="lh-1">
                    <span class="d-block fw-bold text-white" style="font-family: 'Playfair Display', serif; font-size: 1rem;">Henri Asnath</span>
                    <span class="d-block text-uppercase fw-bold" style="color: #D4AF37; font-size: 0.55rem; letter-spacing: 0.2em;">Centre Scolaire</span>
                </div>
            </div>
            <button type="button" class="btn-close btn-close-white" data-bs-dismiss="offcanvas"></button>
        </div>
        <div class="offcanvas-body p-0">
            <div class="p-3">
                <p class="text-uppercase fw-bold mb-2 px-2 mt-2" style="color: rgba(212, 175, 55, 0.7); font-size: 0.65rem; letter-spacing: 0.15em;">Menu principal</p>
                <a href="admin_directeur_etudes.php" class="d-flex align-items-center gap-2 px-3 py-2 rounded-3 mb-1 text-decoration-none fw-medium" style="color: rgba(255,255,255,0.65); font-size: 0.875rem;"><i class="fas fa-home" style="width: 20px; text-align: center;"></i> Tableau de bord</a>
                <a href="liste_eleves.php" class="d-flex align-items-center gap-2 px-3 py-2 rounded-3 mb-1 text-decoration-none fw-medium" style="color: rgba(255,255,255,0.65); font-size: 0.875rem;"><i class="fas fa-users" style="width: 20px; text-align: center;"></i> Élèves</a>
                <a href="admin_classes.php" class="d-flex align-items-center gap-2 px-3 py-2 rounded-3 mb-1 text-decoration-none fw-medium" style="color: rgba(255,255,255,0.65); font-size: 0.875rem;"><i class="fas fa-school" style="width: 20px; text-align: center;"></i> Classes</a>
                <a href="admin_matieres.php" class="d-flex align-items-center gap-2 px-3 py-2 rounded-3 mb-1 text-decoration-none fw-medium" style="color: rgba(255,255,255,0.65); font-size: 0.875rem;"><i class="fas fa-book" style="width: 20px; text-align: center;"></i> Matières</a>
                <a href="admin_competences.php" class="d-flex align-items-center gap-2 px-3 py-2 rounded-3 mb-1 text-decoration-none fw-medium" style="color: rgba(255,255,255,0.65); font-size: 0.875rem;"><i class="fas fa-tasks" style="width: 20px; text-align: center;"></i> Compétences</a>

                <p class="text-uppercase fw-bold mb-2 px-2 mt-4" style="color: rgba(212, 175, 55, 0.7); font-size: 0.65rem; letter-spacing: 0.15em;">Enseignants</p>
                <a href="liste_enseignants.php" class="d-flex align-items-center gap-2 px-3 py-2 rounded-3 mb-1 text-decoration-none fw-medium" style="color: rgba(255,255,255,0.65); font-size: 0.875rem;"><i class="fas fa-chalkboard-teacher" style="width: 20px; text-align: center;"></i> Gestion</a>
                <a href="conception_emploi.php" class="d-flex align-items-center gap-2 px-3 py-2 rounded-3 mb-1 text-decoration-none fw-medium" style="color: rgba(255,255,255,0.65); font-size: 0.875rem;"><i class="fas fa-calendar-check" style="width: 20px; text-align: center;"></i> Planning</a>

                <p class="text-uppercase fw-bold mb-2 px-2 mt-4" style="color: rgba(212, 175, 55, 0.7); font-size: 0.65rem; letter-spacing: 0.15em;">Notes & Bulletins</p>
                <a href="admin_directeur_etudes_notes.php" class="d-flex align-items-center gap-2 px-3 py-2 rounded-3 mb-1 text-decoration-none fw-medium" style="color: rgba(255,255,255,0.65); font-size: 0.875rem;"><i class="fas fa-clipboard-check" style="width: 20px; text-align: center;"></i> Validation des notes</a>
                <a href="historique_notes_validees.php" class="d-flex align-items-center gap-2 px-3 py-2 rounded-3 mb-1 text-decoration-none fw-medium" style="color: rgba(255,255,255,0.65); font-size: 0.875rem;"><i class="fas fa-history" style="width: 20px; text-align: center;"></i> Historique des notes</a>
                <a href="admin_conduite_eleves.php" class="d-flex align-items-center gap-2 px-3 py-2 rounded-3 mb-1 text-decoration-none fw-medium" style="background: rgba(212, 175, 55, 0.15); color: #D4AF37; border-left: 3px solid #D4AF37; font-size: 0.875rem;"><i class="fas fa-user-shield" style="width: 20px; text-align: center;"></i> Conduite des élèves</a>
                <a href="generation_bulletins.php" class="d-flex align-items-center gap-2 px-3 py-2 rounded-3 mb-1 text-decoration-none fw-medium" style="color: rgba(255,255,255,0.65); font-size: 0.875rem;"><i class="fas fa-file-alt" style="width: 20px; text-align: center;"></i> Bulletins</a>
                <a href="admin_envoi_bulletins.php" class="d-flex align-items-center gap-2 px-3 py-2 rounded-3 mb-1 text-decoration-none fw-medium" style="color: rgba(255,255,255,0.65); font-size: 0.875rem;"><i class="fas fa-paper-plane" style="width: 20px; text-align: center;"></i> Envoi Bulletins</a>
                <a href="admin_periodes.php" class="d-flex align-items-center gap-2 px-3 py-2 rounded-3 mb-1 text-decoration-none fw-medium" style="color: rgba(255,255,255,0.65); font-size: 0.875rem;"><i class="fas fa-calendar-alt" style="width: 20px; text-align: center;"></i> Périodes</a>

                <p class="text-uppercase fw-bold mb-2 px-2 mt-4" style="color: rgba(212, 175, 55, 0.7); font-size: 0.65rem; letter-spacing: 0.15em;">Messagerie</p>
                <a href="admin_messagerie.php" class="d-flex align-items-center gap-2 px-3 py-2 rounded-3 mb-1 text-decoration-none fw-medium" style="color: rgba(255,255,255,0.65); font-size: 0.875rem;"><i class="fas fa-envelope" style="width: 20px; text-align: center;"></i> Messagerie</a>

                <a href="logout.php" class="d-flex align-items-center gap-2 px-3 py-2 rounded-3 mt-4 text-decoration-none fw-medium" style="color: #FCA5A5; font-size: 0.875rem;"><i class="fas fa-sign-out-alt" style="width: 20px; text-align: center;"></i> Déconnexion</a>
            </div>
        </div>
    </div>

    <!-- ============================================================ -->
    <!-- ===== SIDEBAR DESKTOP ===== -->
    <!-- ============================================================ -->
    <aside class="d-none d-lg-flex flex-column flex-shrink-0 text-white position-fixed top-0 start-0 h-100 overflow-auto"
           style="width: 260px; background: linear-gradient(180deg, #0A2540 0%, #051A2E 100%); z-index: 1030;">

        <div class="p-4 border-bottom border-white border-opacity-10">
            <div class="d-flex align-items-center gap-2">
                <div class="d-flex align-items-center justify-content-center rounded-3 flex-shrink-0"
                     style="width: 44px; height: 44px; background: linear-gradient(135deg, #D4AF37 0%, #B8941F 100%); box-shadow: 0 8px 20px rgba(212, 175, 55, 0.3);">
                    <i class="fas fa-graduation-cap" style="color: #0A2540; font-size: 1.1rem;"></i>
                </div>
                <div class="lh-1">
                    <span class="d-block fw-black text-white" style="font-family: 'Playfair Display', serif; font-size: 1.05rem;">Henri Asnath</span>
                    <span class="d-block text-uppercase fw-bold" style="color: #D4AF37; font-size: 0.55rem; letter-spacing: 0.2em;">Centre Scolaire</span>
                </div>
            </div>
        </div>

        <div class="p-3 border-bottom border-white border-opacity-10">
            <div class="d-flex align-items-center gap-2 p-2 rounded-3 bg-white bg-opacity-10">
                <div class="d-flex align-items-center justify-content-center rounded-circle flex-shrink-0 fw-bold"
                     style="width: 38px; height: 38px; background: rgba(212, 175, 55, 0.2); color: #D4AF37; border: 1px solid rgba(212, 175, 55, 0.4);">
                    <?= htmlspecialchars($user_initiales) ?>
                </div>
                <div class="flex-grow-1 min-w-0">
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
            <p class="text-uppercase fw-bold mb-2 px-2 mt-2" style="color: rgba(212, 175, 55, 0.7); font-size: 0.65rem; letter-spacing: 0.15em;">Menu principal</p>
            <a href="admin_directeur_etudes.php" class="d-flex align-items-center gap-2 px-3 py-2 rounded-3 mb-1 text-decoration-none fw-medium" style="color: rgba(255,255,255,0.65); font-size: 0.875rem;"><i class="fas fa-home" style="width: 20px; text-align: center;"></i> Tableau de bord</a>
            <a href="liste_eleves.php" class="d-flex align-items-center gap-2 px-3 py-2 rounded-3 mb-1 text-decoration-none fw-medium" style="color: rgba(255,255,255,0.65); font-size: 0.875rem;"><i class="fas fa-users" style="width: 20px; text-align: center;"></i> Élèves</a>
            <a href="admin_classes.php" class="d-flex align-items-center gap-2 px-3 py-2 rounded-3 mb-1 text-decoration-none fw-medium" style="color: rgba(255,255,255,0.65); font-size: 0.875rem;"><i class="fas fa-school" style="width: 20px; text-align: center;"></i> Classes</a>
            <a href="admin_matieres.php" class="d-flex align-items-center gap-2 px-3 py-2 rounded-3 mb-1 text-decoration-none fw-medium" style="color: rgba(255,255,255,0.65); font-size: 0.875rem;"><i class="fas fa-book" style="width: 20px; text-align: center;"></i> Matières</a>
            <a href="admin_competences.php" class="d-flex align-items-center gap-2 px-3 py-2 rounded-3 mb-1 text-decoration-none fw-medium" style="color: rgba(255,255,255,0.65); font-size: 0.875rem;"><i class="fas fa-tasks" style="width: 20px; text-align: center;"></i> Compétences</a>

            <p class="text-uppercase fw-bold mb-2 px-2 mt-4" style="color: rgba(212, 175, 55, 0.7); font-size: 0.65rem; letter-spacing: 0.15em;">Enseignants</p>
          
            <a href="conception_emploi.php" class="d-flex align-items-center gap-2 px-3 py-2 rounded-3 mb-1 text-decoration-none fw-medium" style="color: rgba(255,255,255,0.65); font-size: 0.875rem;"><i class="fas fa-calendar-check" style="width: 20px; text-align: center;"></i> Planning</a>

            <p class="text-uppercase fw-bold mb-2 px-2 mt-4" style="color: rgba(212, 175, 55, 0.7); font-size: 0.65rem; letter-spacing: 0.15em;">Notes & Bulletins</p>
           
            <a href="admin_conduite_eleves.php" class="d-flex align-items-center gap-2 px-3 py-2 rounded-3 mb-1 text-decoration-none fw-medium" style="background: rgba(212, 175, 55, 0.15); color: #D4AF37; border-left: 3px solid #D4AF37; font-size: 0.875rem;"><i class="fas fa-user-shield" style="width: 20px; text-align: center;"></i> Conduite des élèves</a>
            <a href="generation_bulletins.php" class="d-flex align-items-center gap-2 px-3 py-2 rounded-3 mb-1 text-decoration-none fw-medium" style="color: rgba(255,255,255,0.65); font-size: 0.875rem;"><i class="fas fa-file-alt" style="width: 20px; text-align: center;"></i> Bulletins</a>
           
            <a href="admin_periodes.php" class="d-flex align-items-center gap-2 px-3 py-2 rounded-3 mb-1 text-decoration-none fw-medium" style="color: rgba(255,255,255,0.65); font-size: 0.875rem;"><i class="fas fa-calendar-alt" style="width: 20px; text-align: center;"></i> Périodes</a>

            <p class="text-uppercase fw-bold mb-2 px-2 mt-4" style="color: rgba(212, 175, 55, 0.7); font-size: 0.65rem; letter-spacing: 0.15em;">Messagerie</p>
            <a href="admin_messagerie.php" class="d-flex align-items-center gap-2 px-3 py-2 rounded-3 mb-1 text-decoration-none fw-medium" style="color: rgba(255,255,255,0.65); font-size: 0.875rem;"><i class="fas fa-envelope" style="width: 20px; text-align: center;"></i> Messagerie</a>
        </nav>

        <div class="p-3 border-top border-white border-opacity-10">
            <a href="logout.php" class="d-flex align-items-center gap-2 px-3 py-2 rounded-3 text-decoration-none fw-medium" style="color: #FCA5A5; font-size: 0.875rem;"><i class="fas fa-sign-out-alt" style="width: 20px; text-align: center;"></i> Déconnexion</a>
        </div>
    </aside>

    <!-- ============================================================ -->
    <!-- ===== CONTENU PRINCIPAL ===== -->
    <!-- ============================================================ -->
    <main class="flex-grow-1" style="min-width: 0;">
        <div class="p-3 p-lg-4">

            <!-- ===== TOP BAR ===== -->
            <div class="d-flex justify-content-between align-items-center flex-wrap gap-3 mb-4">
                <div class="d-flex align-items-center gap-3">
                    <button class="btn d-lg-none border-0 p-2" type="button"
                            data-bs-toggle="offcanvas" data-bs-target="#sidebarMobile"
                            style="background: white; box-shadow: 0 2px 10px rgba(0,0,0,0.08);">
                        <i class="fas fa-bars" style="color: #0A2540; font-size: 1.2rem;"></i>
                    </button>

                    <div>
                        <h4 class="fw-black mb-1" style="font-family: 'Playfair Display', serif; color: #0A2540;">
                            <i class="fas fa-user-shield me-2" style="color: #D4AF37;"></i>
                            Conduite des élèves
                        </h4>
                        <p class="text-secondary small mb-0">
                            <i class="fas fa-calendar-alt me-1" style="color: #D4AF37;"></i>
                            Année active :
                            <span class="badge rounded-pill ms-2 fw-semibold"
                                  style="background: rgba(10, 37, 64, 0.08); color: #0A2540;">
                                <span class="d-inline-block rounded-circle me-1" style="width:6px; height:6px; background:#10B981;"></span>
                                <?= htmlspecialchars($annee_active['libelle'] ?? 'Aucune') ?>
                            </span>
                        </p>
                    </div>
                </div>

                <div class="d-flex align-items-center gap-2 flex-wrap">
                    <a href="logout.php" class="btn btn-sm rounded-pill fw-semibold"
                       style="background: rgba(220, 38, 38, 0.08); color: #DC2626; border: 1px solid rgba(220, 38, 38, 0.15); padding: 8px 18px;">
                        <i class="fas fa-sign-out-alt me-1"></i> Déconnexion
                    </a>
                </div>
            </div>

            <!-- ===== MESSAGES ===== -->
            <?php if($message): ?>
            <div class="alert border-0 rounded-4 d-flex align-items-center mb-3"
                 style="background: #DCFCE7; color: #166534; border-left: 4px solid #10B981 !important;">
                <i class="fas fa-check-circle me-2"></i>
                <span class="small fw-medium flex-grow-1"><?= htmlspecialchars($message) ?></span>
                <button type="button" class="btn-close" data-bs-dismiss="alert"></button>
            </div>
            <?php endif; ?>
            <?php if($erreur): ?>
            <div class="alert border-0 rounded-4 d-flex align-items-center mb-3"
                 style="background: #FEE2E2; color: #991B1B; border-left: 4px solid #DC2626 !important;">
                <i class="fas fa-exclamation-circle me-2"></i>
                <span class="small fw-medium flex-grow-1"><?= htmlspecialchars($erreur) ?></span>
                <button type="button" class="btn-close" data-bs-dismiss="alert"></button>
            </div>
            <?php endif; ?>

            <!-- ===== STATISTIQUES ===== -->
            <div class="row g-3 mb-4">
                <div class="col-6 col-md-3">
                    <div class="card border-0 rounded-4 shadow-sm p-3 h-100 text-center">
                        <div class="d-flex justify-content-center mb-2">
                            <div class="d-flex align-items-center justify-content-center rounded-3"
                                 style="width: 48px; height: 48px; background: rgba(59, 130, 246, 0.12); color: #2563EB; font-size: 1.3rem;">
                                <i class="fas fa-users"></i>
                            </div>
                        </div>
                        <div class="fw-black" style="font-size: 1.85rem; color: #0A2540; letter-spacing: -0.5px;"><?= $total_eleves ?></div>
                        <div class="small text-secondary fw-semibold">Élèves actifs</div>
                    </div>
                </div>
                <div class="col-6 col-md-3">
                    <div class="card border-0 rounded-4 shadow-sm p-3 h-100 text-center">
                        <div class="d-flex justify-content-center mb-2">
                            <div class="d-flex align-items-center justify-content-center rounded-3"
                                 style="width: 48px; height: 48px; background: rgba(16, 185, 129, 0.12); color: #059669; font-size: 1.3rem;">
                                <i class="fas fa-check-circle"></i>
                            </div>
                        </div>
                        <div class="fw-black" style="font-size: 1.85rem; color: #059669; letter-spacing: -0.5px;"><?= $total_avec_conduite ?></div>
                        <div class="small text-secondary fw-semibold">Avec conduite</div>
                    </div>
                </div>
                <div class="col-6 col-md-3">
                    <div class="card border-0 rounded-4 shadow-sm p-3 h-100 text-center">
                        <div class="d-flex justify-content-center mb-2">
                            <div class="d-flex align-items-center justify-content-center rounded-3"
                                 style="width: 48px; height: 48px; background: rgba(245, 158, 11, 0.12); color: #D97706; font-size: 1.3rem;">
                                <i class="fas fa-hourglass-half"></i>
                            </div>
                        </div>
                        <div class="fw-black" style="font-size: 1.85rem; color: #D97706; letter-spacing: -0.5px;"><?= max(0, $total_eleves - $total_avec_conduite) ?></div>
                        <div class="small text-secondary fw-semibold">En attente</div>
                    </div>
                </div>
                <div class="col-6 col-md-3">
                    <div class="card border-0 rounded-4 shadow-sm p-3 h-100 text-center">
                        <div class="d-flex justify-content-center mb-2">
                            <div class="d-flex align-items-center justify-content-center rounded-3"
                                 style="width: 48px; height: 48px; background: rgba(139, 92, 246, 0.12); color: #7C3AED; font-size: 1.3rem;">
                                <i class="fas fa-school"></i>
                            </div>
                        </div>
                        <div class="fw-black" style="font-size: 1.85rem; color: #7C3AED; letter-spacing: -0.5px;"><?= count($classes) ?></div>
                        <div class="small text-secondary fw-semibold">Classes</div>
                    </div>
                </div>
            </div>

            <!-- ===== INFO ===== -->
            <div class="card border-0 rounded-4 shadow-sm mb-4"
                 style="background: #EBF4FF; border-left: 4px solid #4A6CF7 !important;">
                <div class="card-body p-4">
                    <div class="small" style="color: #1e293b; line-height: 1.7;">
                        <i class="fas fa-info-circle me-2" style="color: #4A6CF7;"></i>
                        Pour chaque classe, choisissez d'abord le <strong>type de période</strong>
                        (mensuel / trimestriel / annuel selon le cycle), puis la <strong>période précise</strong>
                        (ex : Octobre, 1er Trimestre…). La conduite
                        (<strong>Bonne</strong>, <strong>Assez bonne</strong>, <strong>Mauvaise</strong>) est enregistrée
                        <strong>par période</strong> et sera reportée automatiquement sur le bulletin correspondant.
                    </div>
                </div>
            </div>

            <!-- ===== FILTRES ===== -->
            <div class="card border-0 rounded-4 shadow-sm mb-4">
                <div class="card-body p-4">
                    <h6 class="fw-bold mb-3" style="color: #0A2540;">
                        <i class="fas fa-filter me-2" style="color: #D4AF37;"></i> Filtrer par niveau et classe
                    </h6>
                    <div class="row g-3">
                        <div class="col-md-4">
                            <label class="form-label fw-semibold small">Niveau</label>
                            <select id="selectNiveau" class="form-select rounded-3 border-0 shadow-sm"
                                    style="padding: 10px 14px; background: #F8FAFC;">
                                <option value="">-- Tous les niveaux --</option>
                                <?php foreach($classes_par_niveau as $niveau_libelle => $liste): ?>
                                <option value="<?= htmlspecialchars($niveau_libelle) ?>">
                                    <?= htmlspecialchars($niveau_libelle) ?> (<?= count($liste) ?> classe(s))
                                </option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                        <div class="col-md-4">
                            <label class="form-label fw-semibold small">Classe</label>
                            <select id="selectClasse" class="form-select rounded-3 border-0 shadow-sm"
                                    style="padding: 10px 14px; background: #F8FAFC;">
                                <option value="">-- Toutes les classes --</option>
                            </select>
                        </div>
                        <div class="col-md-4 d-flex align-items-end">
                            <button type="button" id="btnReset" class="btn w-100 rounded-pill fw-semibold"
                                    style="background: rgba(10, 37, 64, 0.08); color: #0A2540; border: none; padding: 10px 14px;">
                                <i class="fas fa-redo me-1"></i> Réinitialiser
                            </button>
                        </div>
                    </div>
                </div>
            </div>

            <!-- ===== ACCORDÉON PAR NIVEAU ===== -->
            <?php if(empty($classes_par_niveau)): ?>
                <div class="card border-0 rounded-4 shadow-sm mb-4">
                    <div class="card-body p-5 text-center text-secondary">
                        <i class="fas fa-school" style="font-size: 3rem; color: #CBD5E1;"></i>
                        <h6 class="mt-3 fw-bold" style="color: #0A2540;">Aucune classe enregistrée</h6>
                    </div>
                </div>
            <?php else: ?>
                <div class="accordion" id="accordionConduite">
                    <?php $acc_index = 0; ?>
                    <?php foreach($classes_par_niveau as $niveau_libelle => $liste_classes): ?>
                        <?php
                        $type_niveau = determinerTypeNiveau($niveau_libelle);
                        $badge_class = 'badge-niveau-' . $type_niveau;
                        $type_affichage = libelleTypeNiveau($niveau_libelle);

                        $nb_eleves_niveau = 0;
                        $nb_saisis_niveau = 0;
                        foreach($liste_classes as $cl) {
                            if(isset($eleves_par_classe[(int)$cl['id_classe']])) {
                                foreach($eleves_par_classe[(int)$cl['id_classe']] as $el) {
                                    $nb_eleves_niveau++;
                                    if(!empty($conduites_existantes[(int)$el['id_eleve']])) $nb_saisis_niveau++;
                                }
                            }
                        }
                        ?>
                        <div class="accordion-item niveau-item border-0 rounded-4 mb-2" style="background: #F8FAFC;" data-niveau="<?= htmlspecialchars($niveau_libelle) ?>">
                            <h2 class="accordion-header" id="heading-conduite-<?= $acc_index ?>">
                                <button class="accordion-button <?= $acc_index > 0 ? 'collapsed' : '' ?> rounded-4 fw-semibold"
                                        type="button"
                                        data-bs-toggle="collapse"
                                        data-bs-target="#collapse-conduite-<?= $acc_index ?>"
                                        aria-expanded="<?= $acc_index === 0 ? 'true' : 'false' ?>"
                                        style="background: #F8FAFC; color: #0A2540;">
                                    <i class="fas fa-layer-group me-2" style="color: #D4AF37;"></i>
                                    <?= htmlspecialchars($niveau_libelle) ?>
                                    <span class="badge rounded-pill fw-semibold ms-2 <?= $badge_class ?>" style="font-size: 0.65rem; padding: 4px 12px;">
                                        <?= htmlspecialchars($type_affichage) ?>
                                    </span>
                                    <span class="badge rounded-pill ms-2"
                                          style="background: rgba(10, 37, 64, 0.08); color: #0A2540; font-size: 0.65rem; padding: 4px 12px;">
                                        <?= count($liste_classes) ?> classe(s)
                                    </span>
                                    <span class="badge rounded-pill ms-2"
                                          style="background: rgba(212, 175, 55, 0.15); color: #B8941F; font-size: 0.65rem; padding: 4px 12px;">
                                        <?= $nb_eleves_niveau ?> élève(s)
                                    </span>
                                </button>
                            </h2>
                            <div id="collapse-conduite-<?= $acc_index ?>"
                                 class="accordion-collapse collapse <?= $acc_index === 0 ? 'show' : '' ?>"
                                 data-bs-parent="#accordionConduite">
                                <div class="accordion-body">
                                    <?php if(empty($liste_classes)): ?>
                                        <p class="text-muted small mb-0">Aucune classe dans ce niveau.</p>
                                    <?php else: ?>
                                        <?php foreach($liste_classes as $classe): ?>
                                            <?php
                                            $id_classe = (int)$classe['id_classe'];
                                            $liste_eleves = $eleves_par_classe[$id_classe] ?? [];
                                            $periodes_par_type = $periodes_par_classe[$id_classe] ?? [];

                                            $types_dispos = [];
                                            foreach(['mensuel', 'trimestriel', 'annuel'] as $t) {
                                                if(!empty($periodes_par_type[$t])) $types_dispos[] = $t;
                                            }
                                            $type_defaut = $types_dispos[0] ?? '';
                                            ?>
                                            <div class="classe-bloc mb-4 classe-item"
                                                 data-classe-id="<?= $id_classe ?>"
                                                 data-classe-libelle="<?= htmlspecialchars($classe['libelle']) ?>"
                                                 data-niveau="<?= htmlspecialchars($niveau_libelle) ?>">
                                                <div class="d-flex justify-content-between align-items-center mb-2">
                                                    <h6 class="mb-0 fw-bold" style="color: #0A2540;">
                                                        <i class="fas fa-door-open me-2" style="color: #D4AF37;"></i>
                                                        <?= htmlspecialchars($classe['libelle']) ?>
                                                        <span class="badge rounded-pill ms-2"
                                                              style="background: rgba(10, 37, 64, 0.08); color: #0A2540; font-size: 0.7rem; padding: 4px 12px;">
                                                            <?= count($liste_eleves) ?> élève(s)
                                                        </span>
                                                    </h6>
                                                </div>

                                                <?php if(empty($liste_eleves)): ?>
                                                    <div class="alert border-0 rounded-4 mb-0 d-flex align-items-center"
                                                         style="background: #FEF3C7; color: #92400E; border-left: 4px solid #F59E0B !important;">
                                                        <i class="fas fa-exclamation-triangle me-2"></i>
                                                        <span class="small fw-medium">Aucun élève actif inscrit dans cette classe.</span>
                                                    </div>
                                                <?php elseif(empty($types_dispos)): ?>
                                                    <div class="alert border-0 rounded-4 mb-0 d-flex align-items-center"
                                                         style="background: #FEF3C7; color: #92400E; border-left: 4px solid #F59E0B !important;">
                                                        <i class="fas fa-exclamation-triangle me-2"></i>
                                                        <span class="small fw-medium">
                                                            Aucune période définie pour cette classe dans l'année active.
                                                            Vérifiez la page <a href="admin_periodes.php" class="fw-bold">Périodes</a>.
                                                        </span>
                                                    </div>
                                                <?php else: ?>
                                                    <form method="POST" class="form-conduite" data-classe-id="<?= $id_classe ?>">
                                                        <input type="hidden" name="action" value="enregistrer_conduite">
                                                        <input type="hidden" name="id_classe" value="<?= $id_classe ?>">

                                                        <!-- ===== SÉLECTION TYPE + PÉRIODE ===== -->
                                                        <div class="periode-selector">
                                                            <div class="champ">
                                                                <label class="form-label fw-semibold small mb-1" style="color: #4A6CF7;">Type de période *</label>
                                                                <select class="form-select rounded-3 border-0 shadow-sm select-type-periode"
                                                                        data-classe-id="<?= $id_classe ?>"
                                                                        style="padding: 8px 14px; background: white; font-size: 0.85rem;">
                                                                    <?php foreach($types_dispos as $t): ?>
                                                                        <option value="<?= $t ?>" <?= $t === $type_defaut ? 'selected' : '' ?>>
                                                                            <?= ucfirst($t) ?>
                                                                        </option>
                                                                    <?php endforeach; ?>
                                                                </select>
                                                            </div>
                                                            <div class="champ" style="min-width:260px;">
                                                                <label class="form-label fw-semibold small mb-1" style="color: #4A6CF7;">Période précise *</label>
                                                                <select name="periode_specifique"
                                                                        class="form-select rounded-3 border-0 shadow-sm select-periode-specifique"
                                                                        data-classe-id="<?= $id_classe ?>"
                                                                        style="padding: 8px 14px; background: white; font-size: 0.85rem;"
                                                                        required>
                                                                    <?php
                                                                    $periodes_du_type_defaut = $periodes_par_type[$type_defaut] ?? [];
                                                                    foreach($periodes_du_type_defaut as $p):
                                                                    ?>
                                                                        <option value="<?= htmlspecialchars($p['libelle']) ?>">
                                                                            <?= htmlspecialchars($p['libelle']) ?>
                                                                        </option>
                                                                    <?php endforeach; ?>
                                                                </select>
                                                                <input type="hidden" name="type_periode"
                                                                       class="input-type-periode"
                                                                       value="<?= htmlspecialchars($type_defaut) ?>">
                                                            </div>
                                                            <div style="flex:1; min-width:220px;">
                                                                <small class="text-secondary">
                                                                    <i class="fas fa-info-circle me-1" style="color: #D4AF37;"></i>
                                                                    Les conduites déjà saisies pour la période choisie sont
                                                                    automatiquement rechargées ci-dessous.
                                                                </small>
                                                            </div>
                                                        </div>

                                                        <div class="table-responsive">
                                                            <table class="table table-hover align-middle mb-0">
                                                                <thead>
                                                                    <tr>
                                                                        <th class="text-uppercase small fw-bold text-secondary" style="font-size: 0.7rem; background: #F8FAFC; padding: 12px 15px; width: 90px;">Matricule</th>
                                                                        <th class="text-uppercase small fw-bold text-secondary" style="font-size: 0.7rem; background: #F8FAFC; padding: 12px 15px;">Élève</th>
                                                                        <th class="text-uppercase small fw-bold text-secondary" style="font-size: 0.7rem; background: #F8FAFC; padding: 12px 15px; width: 35%;">Conduite</th>
                                                                        <th class="text-uppercase small fw-bold text-secondary text-center" style="font-size: 0.7rem; background: #F8FAFC; padding: 12px 15px; width: 120px;">Statut</th>
                                                                    </tr>
                                                                </thead>
                                                                <tbody>
                                                                    <?php foreach($liste_eleves as $el):
                                                                        $id_el = (int)$el['id_eleve'];
                                                                    ?>
                                                                    <tr class="eleve-row" data-eleve-id="<?= $id_el ?>">
                                                                        <td><strong style="color: #0A2540;"><?= htmlspecialchars($el['matricule'] ?? '-') ?></strong></td>
                                                                        <td><?= htmlspecialchars($el['nom'] . ' ' . $el['prenom']) ?></td>
                                                                        <td>
                                                                            <select name="conduite[<?= $id_el ?>]"
                                                                                    class="form-select rounded-3 border-0 conduite-select"
                                                                                    data-eleve-id="<?= $id_el ?>"
                                                                                    style="padding: 8px 12px; background: #F8FAFC; min-width: 170px; font-size: 0.85rem;">
                                                                                <option value="">-- Non renseignée --</option>
                                                                                <?php foreach(CONDUITES_POSSIBLES as $val): ?>
                                                                                    <option value="<?= htmlspecialchars($val) ?>">
                                                                                        <?= htmlspecialchars($val) ?>
                                                                                    </option>
                                                                                <?php endforeach; ?>
                                                                            </select>
                                                                        </td>
                                                                        <td class="text-center">
                                                                            <span class="badge rounded-pill fw-semibold statut-conduite"
                                                                                  style="background: #FEE2E2; color: #991B1B; font-size: 0.7rem; padding: 5px 12px;">
                                                                                <i class="fas fa-minus me-1"></i> Vide
                                                                            </span>
                                                                        </td>
                                                                    </tr>
                                                                    <?php endforeach; ?>
                                                                </tbody>
                                                            </table>
                                                        </div>

                                                        <div class="d-flex justify-content-end gap-2 pt-3 mt-3 border-top">
                                                            <button type="reset" class="btn rounded-pill fw-semibold px-4"
                                                                    style="background: rgba(10, 37, 64, 0.08); color: #0A2540; border: none; padding: 10px 24px;">
                                                                <i class="fas fa-undo me-1"></i> Annuler
                                                            </button>
                                                            <button type="submit" class="btn rounded-pill fw-semibold px-4"
                                                                    style="background: #DCFCE7; color: #166534; border: none; padding: 10px 24px;">
                                                                <i class="fas fa-save me-1"></i> Enregistrer la conduite
                                                            </button>
                                                        </div>
                                                    </form>
                                                <?php endif; ?>
                                            </div>
                                        <?php endforeach; ?>
                                    <?php endif; ?>
                                </div>
                            </div>
                        </div>
                        <?php $acc_index++; ?>
                    <?php endforeach; ?>
                </div>
            <?php endif; ?>

            <!-- ===== FOOTER ===== -->
            <div class="text-center text-secondary py-4 mt-4 border-top">
                <small>&copy; <?= date('Y') ?> Centre Scolaire Henri Asnath — Tous droits réservés</small>
            </div>

        </div>
    </main>

</div>

<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/js/bootstrap.bundle.min.js"></script>

<script>
// ===== DONNÉES PHP → JS =====
const PERIODES_PAR_CLASSE = <?= json_encode(
    array_map(function($groupees){
        $out = [];
        foreach($groupees as $type => $liste){
            $out[$type] = array_map(fn($p) => [
                'id_periode' => (int)$p['id_periode'],
                'libelle'    => $p['libelle'],
                'type'       => $p['type'],
            ], $liste);
        }
        return $out;
    }, $periodes_par_classe),
    JSON_UNESCAPED_UNICODE
) ?>;

const CONDUITES_EXISTANTES = <?= json_encode($conduites_existantes, JSON_UNESCAPED_UNICODE) ?>;

// ===== FILTRES =====
const selectNiveau = document.getElementById('selectNiveau');
const selectClasse = document.getElementById('selectClasse');
const btnReset = document.getElementById('btnReset');
const niveauItems = document.querySelectorAll('.niveau-item');
const classeItems = document.querySelectorAll('.classe-item');

const classesParNiveau = {};
classeItems.forEach(el => {
    const niv = el.dataset.niveau;
    const lib = el.dataset.classeLibelle;
    const id = el.dataset.classeId;
    if (!classesParNiveau[niv]) classesParNiveau[niv] = [];
    classesParNiveau[niv].push({ id, lib });
});

function remplirSelectClasse(niveau) {
    selectClasse.innerHTML = '<option value="">-- Toutes les classes --</option>';
    if (!niveau) return;
    (classesParNiveau[niveau] || []).forEach(c => {
        const opt = document.createElement('option');
        opt.value = c.id;
        opt.textContent = c.lib;
        selectClasse.appendChild(opt);
    });
}

function appliquerFiltres() {
    const niveau = selectNiveau.value;
    const classeId = selectClasse.value;

    niveauItems.forEach(item => {
        item.style.display = (!niveau || item.dataset.niveau === niveau) ? '' : 'none';
    });

    classeItems.forEach(item => {
        let visible = true;
        if (niveau && item.dataset.niveau !== niveau) visible = false;
        if (classeId && item.dataset.classeId !== classeId) visible = false;
        item.style.display = visible ? '' : 'none';

        if (visible && classeId) {
            const collapse = item.closest('.accordion-collapse');
            if (collapse && !collapse.classList.contains('show')) {
                const btn = document.querySelector('[data-bs-target="#' + collapse.id + '"]');
                if (btn) new bootstrap.Collapse(collapse, { toggle: true });
            }
        }
    });
}

selectNiveau?.addEventListener('change', function() {
    remplirSelectClasse(this.value);
    appliquerFiltres();
});
selectClasse?.addEventListener('change', appliquerFiltres);
btnReset?.addEventListener('click', function() {
    selectNiveau.value = '';
    selectClasse.innerHTML = '<option value="">-- Toutes les classes --</option>';
    appliquerFiltres();
});

// ===== GESTION TYPE PÉRIODE → PÉRIODE PRÉCISE =====
function recalculerPeriodesSpecifiques(selectType) {
    const form = selectType.closest('form');
    if (!form) return;

    const classeId = form.dataset.classeId;
    const type = selectType.value;
    const selectSpec = form.querySelector('.select-periode-specifique');
    const inputType = form.querySelector('.input-type-periode');

    if (inputType) inputType.value = type;

    const periodesType = (PERIODES_PAR_CLASSE[classeId] && PERIODES_PAR_CLASSE[classeId][type]) || [];
    selectSpec.innerHTML = '';
    periodesType.forEach(p => {
        const opt = document.createElement('option');
        opt.value = p.libelle;
        opt.textContent = p.libelle;
        selectSpec.appendChild(opt);
    });

    if (periodesType.length > 0) {
        chargerConduites(form, periodesType[0].id_periode);
    } else {
        chargerConduites(form, null);
    }
}

function chargerConduites(form, idPeriode) {
    form.querySelectorAll('.conduite-select').forEach(selectCond => {
        const idEleve = selectCond.dataset.eleveId;
        let valeur = '';
        if (idPeriode && CONDUITES_EXISTANTES[idEleve] && CONDUITES_EXISTANTES[idEleve][idPeriode]) {
            valeur = CONDUITES_EXISTANTES[idEleve][idPeriode];
        }
        selectCond.value = valeur;
        majStatut(selectCond);
    });
}

function idPeriodeDepuisLibelle(classeId, type, libelle) {
    const liste = (PERIODES_PAR_CLASSE[classeId] && PERIODES_PAR_CLASSE[classeId][type]) || [];
    const found = liste.find(p => p.libelle === libelle);
    return found ? found.id_periode : null;
}

function majStatut(selectCond) {
    const tr = selectCond.closest('tr');
    if (!tr) return;
    const statut = tr.querySelector('.statut-conduite');
    if (!statut) return;
    if (selectCond.value && selectCond.value.trim() !== '') {
        statut.style.background = '#DCFCE7';
        statut.style.color = '#166534';
        statut.innerHTML = '<i class="fas fa-check me-1"></i> Saisi';
    } else {
        statut.style.background = '#FEE2E2';
        statut.style.color = '#991B1B';
        statut.innerHTML = '<i class="fas fa-minus me-1"></i> Vide';
    }
}

// Initialisation de chaque formulaire de classe
document.querySelectorAll('.form-conduite').forEach(form => {
    const selectType = form.querySelector('.select-type-periode');
    const selectSpec = form.querySelector('.select-periode-specifique');

    if (!selectType || !selectSpec) return;

    selectType.addEventListener('change', function() {
        recalculerPeriodesSpecifiques(this);
    });

    selectSpec.addEventListener('change', function() {
        const classeId = form.dataset.classeId;
        const type = selectType.value;
        const libelle = this.value;
        const idPeriode = idPeriodeDepuisLibelle(classeId, type, libelle);
        chargerConduites(form, idPeriode);
    });

    recalculerPeriodesSpecifiques(selectType);
});

// Mettre à jour le statut visuel quand l'utilisateur change une conduite
document.querySelectorAll('.conduite-select').forEach(sel => {
    sel.addEventListener('change', function() {
        majStatut(this);
    });
});
</script>

</body>
</html>