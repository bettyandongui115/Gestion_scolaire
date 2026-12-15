<?php
// admin_matieres.php - Gestion des matières
session_start();
if (!isset($_SESSION['user_id'])) { header('Location: login.php'); exit; }
require_once 'database.php';

$type_utilisateur = $_SESSION['type_utilisateur'] ?? '';
$user_id = (int)$_SESSION['user_id'];
$roles_autorises = ['DIRECTEUR_ETUDES','PROMOTEUR','DG','DGA','DAF'];
$acces_autorise = false;
$role_nom = '';

if ($type_utilisateur === 'utilisateur') {
    $stmt = $pdo->prepare("SELECT r.nom_role FROM utilisateurs u JOIN roles r ON u.id_role=r.id_role WHERE u.id_utilisateur=?");
    $stmt->execute([$user_id]);
    $role = $stmt->fetch();
} elseif ($type_utilisateur === 'personnel') {
    $stmt = $pdo->prepare("SELECT r.nom_role FROM personnel_administratif p LEFT JOIN roles r ON p.id_role=r.id_role WHERE p.id_personnel=? AND p.actif=1");
    $stmt->execute([$user_id]);
    $role = $stmt->fetch();
} else {
    $role = false;
}
if ($role && in_array($role['nom_role'], $roles_autorises, true)) {
    $acces_autorise = true;
    $role_nom = $role['nom_role'];
}
if (!$acces_autorise) { header('Location: acces_refuse.php'); exit; }

if ($type_utilisateur === 'utilisateur') {
    $stmt = $pdo->prepare("SELECT * FROM utilisateurs WHERE id_utilisateur=?");
} else {
    $stmt = $pdo->prepare("SELECT * FROM personnel_administratif WHERE id_personnel=?");
}
$stmt->execute([$user_id]);
$user = $stmt->fetch() ?: [];

// ===== FONCTIONS DE CLASSIFICATION DES NIVEAUX =====
function determinerTypeNiveau($libelle) {
    $libelle = trim((string)$libelle);
    $normalise = function_exists('mb_strtolower') ? mb_strtolower($libelle, 'UTF-8') : strtolower($libelle);
    if (strpos($normalise, 'crèche') !== false || strpos($normalise, 'creche') !== false) return 'creche';
    if (strpos($normalise, 'préscolaire') !== false || strpos($normalise, 'prescolaire') !== false || strpos($normalise, 'maternelle') !== false) return 'prescolaire';
    if (strpos($normalise, 'collège') !== false || strpos($normalise, 'college') !== false || preg_match('/^(6e|5e|4e|3e|6ème|5ème|4ème|3ème)\b/iu', $libelle)) return 'college';
    if (strpos($normalise, 'lycée') !== false || strpos($normalise, 'lycee') !== false || preg_match('/^(seconde|1ère|terminale|2nde|2de)\b/iu', $libelle)) return 'lycee';
    return 'primaire';
}

function estNiveauCollege($libelle) { return determinerTypeNiveau($libelle) === 'college'; }
function estNiveauLycee($libelle) { return determinerTypeNiveau($libelle) === 'lycee'; }

function libelleTypeNiveau($libelle) {
    switch (determinerTypeNiveau($libelle)) {
        case 'creche': return 'Crèche';
        case 'prescolaire': return 'Préscolaire';
        case 'college': return 'Collège';
        case 'lycee': return 'Lycée';
        default: return 'Primaire';
    }
}

function estCrecheOuPrescolaire($libelle) {
    $type = determinerTypeNiveau($libelle);
    return $type === 'creche' || $type === 'prescolaire';
}

function estMatiereSysteme($libelle) {
    $libelle = preg_replace('/\s+/', ' ', trim((string)$libelle));
    return mb_strtolower($libelle, 'UTF-8') === 'toutes matières';
}

// ===== VÉRIFIER ET AJOUTER id_niveau ET id_classe SI NÉCESSAIRE =====
try {
    $stmt = $pdo->query("SHOW COLUMNS FROM matieres LIKE 'id_niveau'");
    if (!$stmt->fetch()) {
        $pdo->exec("ALTER TABLE matieres ADD COLUMN id_niveau INT NULL AFTER libelle");
        try { $pdo->exec("ALTER TABLE matieres ADD CONSTRAINT fk_matiere_niveau FOREIGN KEY (id_niveau) REFERENCES niveaux(id_niveau) ON DELETE SET NULL"); } catch (PDOException $e) {}
    }
    $stmt = $pdo->query("SHOW COLUMNS FROM matieres LIKE 'id_classe'");
    if (!$stmt->fetch()) {
        $pdo->exec("ALTER TABLE matieres ADD COLUMN id_classe INT NULL AFTER id_niveau");
        try { $pdo->exec("ALTER TABLE matieres ADD CONSTRAINT fk_matiere_classe FOREIGN KEY (id_classe) REFERENCES classes(id_classe) ON DELETE SET NULL"); } catch (PDOException $e) {}
    }
} catch (PDOException $e) {}

$message = '';
$erreur = '';

// ============================================================================
// AJOUTER UNE MATIÈRE
// ============================================================================
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'ajouter_matiere') {
    $libelle = trim($_POST['libelle'] ?? '');
    $coefficient = trim($_POST['coefficient'] ?? '');
    $id_niveau = !empty($_POST['id_niveau']) ? (int)$_POST['id_niveau'] : null;
    $id_classe = !empty($_POST['id_classe']) ? (int)$_POST['id_classe'] : null;

    if ($libelle === '') {
        $erreur = 'Le nom de la matière est obligatoire.';
    } elseif (estMatiereSysteme($libelle)) {
        $erreur = '« Toutes matières » est une matière système réservée à la gestion automatique.';
    } elseif (!$id_niveau) {
        $erreur = 'Veuillez sélectionner le cycle de cette matière.';
    } elseif ($coefficient === '' || !is_numeric($coefficient) || (float)$coefficient <= 0) {
        $erreur = 'Le coefficient doit être un nombre supérieur à 0.';
    } else {
        $stmt = $pdo->prepare("SELECT COUNT(*) FROM niveaux WHERE id_niveau=?");
        $stmt->execute([$id_niveau]);
        if ((int)$stmt->fetchColumn() === 0) {
            $erreur = 'Le cycle sélectionné est invalide.';
        } else {
            $stmt = $pdo->prepare("SELECT libelle FROM niveaux WHERE id_niveau=?");
            $stmt->execute([$id_niveau]);
            $niveau_info = $stmt->fetch();
            if ($niveau_info && estCrecheOuPrescolaire($niveau_info['libelle'])) {
                $erreur = 'Les matières ne sont pas disponibles pour la Crèche et le Préscolaire. Utilisez la gestion des compétences.';
            } else {
                if ($id_classe) {
                    $stmt = $pdo->prepare("SELECT COUNT(*) FROM classes WHERE id_classe=? AND id_niveau=?");
                    $stmt->execute([$id_classe, $id_niveau]);
                    if ((int)$stmt->fetchColumn() === 0) {
                        $erreur = 'La classe sélectionnée n\'existe pas ou n\'appartient pas à ce cycle.';
                    }
                }
                if (!$erreur) {
                    $sql = "SELECT COUNT(*) FROM matieres WHERE LOWER(TRIM(libelle))=LOWER(TRIM(?)) AND id_niveau=?";
                    $params = [$libelle, $id_niveau];
                    if ($id_classe) {
                        $sql .= " AND (id_classe=? OR id_classe IS NULL)";
                        $params[] = $id_classe;
                    } else {
                        $sql .= " AND id_classe IS NULL";
                    }
                    $stmt = $pdo->prepare($sql);
                    $stmt->execute($params);
                    if ((int)$stmt->fetchColumn() > 0) {
                        $erreur = 'Cette matière existe déjà dans ce cycle' . ($id_classe ? ' pour cette classe' : '');
                    } else {
                        $stmt = $pdo->prepare("INSERT INTO matieres (libelle, coefficient, id_niveau, id_classe) VALUES (?, ?, ?, ?)");
                        $stmt->execute([$libelle, (float)$coefficient, $id_niveau, $id_classe]);
                        $message = 'Matière ajoutée avec succès !';
                    }
                }
            }
        }
    }
}

// ============================================================================
// MODIFIER UNE MATIÈRE
// ============================================================================
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'modifier_matiere') {
    $id = (int)($_POST['id_matiere'] ?? 0);
    $libelle = trim($_POST['libelle'] ?? '');
    $coefficient = trim($_POST['coefficient'] ?? '');
    $id_niveau = !empty($_POST['id_niveau']) ? (int)$_POST['id_niveau'] : null;
    $id_classe = !empty($_POST['id_classe']) ? (int)$_POST['id_classe'] : null;

    $stmt = $pdo->prepare("SELECT libelle FROM matieres WHERE id_matiere=?");
    $stmt->execute([$id]);
    $existante = $stmt->fetch();

    if (!$existante) {
        $erreur = 'La matière demandée n\'existe pas.';
    } elseif (estMatiereSysteme($existante['libelle'])) {
        $erreur = '« Toutes matières » est une matière système et ne peut pas être modifiée ici.';
    } elseif ($libelle === '') {
        $erreur = 'Le nom de la matière est obligatoire.';
    } elseif (estMatiereSysteme($libelle)) {
        $erreur = 'Le nom « Toutes matières » est réservé au système.';
    } elseif (!$id_niveau) {
        $erreur = 'Veuillez sélectionner le cycle de cette matière.';
    } elseif ($coefficient === '' || !is_numeric($coefficient) || (float)$coefficient <= 0) {
        $erreur = 'Le coefficient doit être un nombre supérieur à 0.';
    } else {
        $stmt = $pdo->prepare("SELECT COUNT(*) FROM niveaux WHERE id_niveau=?");
        $stmt->execute([$id_niveau]);
        if ((int)$stmt->fetchColumn() === 0) {
            $erreur = 'Le cycle sélectionné est invalide.';
        } else {
            $stmt = $pdo->prepare("SELECT libelle FROM niveaux WHERE id_niveau=?");
            $stmt->execute([$id_niveau]);
            $niveau_info = $stmt->fetch();
            if ($niveau_info && estCrecheOuPrescolaire($niveau_info['libelle'])) {
                $erreur = 'Les matières ne sont pas disponibles pour la Crèche et le Préscolaire. Utilisez la gestion des compétences.';
            } else {
                if ($id_classe) {
                    $stmt = $pdo->prepare("SELECT COUNT(*) FROM classes WHERE id_classe=? AND id_niveau=?");
                    $stmt->execute([$id_classe, $id_niveau]);
                    if ((int)$stmt->fetchColumn() === 0) {
                        $erreur = 'La classe sélectionnée n\'existe pas ou n\'appartient pas à ce cycle.';
                    }
                }
                if (!$erreur) {
                    $sql = "SELECT COUNT(*) FROM matieres WHERE LOWER(TRIM(libelle))=LOWER(TRIM(?)) AND id_niveau=? AND id_matiere!=?";
                    $params = [$libelle, $id_niveau, $id];
                    if ($id_classe) {
                        $sql .= " AND (id_classe=? OR id_classe IS NULL)";
                        $params[] = $id_classe;
                    } else {
                        $sql .= " AND id_classe IS NULL";
                    }
                    $stmt = $pdo->prepare($sql);
                    $stmt->execute($params);
                    if ((int)$stmt->fetchColumn() > 0) {
                        $erreur = 'Une autre matière porte déjà ce nom dans ce cycle' . ($id_classe ? ' pour cette classe' : '');
                    } else {
                        $stmt = $pdo->prepare("UPDATE matieres SET libelle=?, coefficient=?, id_niveau=?, id_classe=? WHERE id_matiere=?");
                        $stmt->execute([$libelle, (float)$coefficient, $id_niveau, $id_classe, $id]);
                        $message = 'Matière modifiée avec succès !';
                    }
                }
            }
        }
    }
}

// ============================================================================
// SUPPRIMER UNE MATIÈRE
// ============================================================================
if (isset($_GET['supprimer'], $_GET['id'])) {
    $id = (int)$_GET['id'];
    $stmt = $pdo->prepare("SELECT libelle FROM matieres WHERE id_matiere=?");
    $stmt->execute([$id]);
    $matiere = $stmt->fetch();

    if (!$matiere) {
        $erreur = 'La matière demandée n\'existe pas.';
    } elseif (estMatiereSysteme($matiere['libelle'])) {
        $erreur = '« Toutes matières » est une matière système et ne peut pas être supprimée.';
    } else {
        try {
            $stmt = $pdo->prepare("DELETE FROM matieres WHERE id_matiere=?");
            $stmt->execute([$id]);
            $message = 'Matière supprimée avec succès.';
        } catch (PDOException $e) {
            $erreur = 'Impossible de supprimer cette matière : elle est utilisée dans des évaluations ou des attributions de classe existantes.';
        }
    }
}

// ============================================================================
// DONNÉES : EXCLURE Crèche, Préscolaire et leurs classes
// ============================================================================
$ids_exclus = [];
$stmt = $pdo->query("SELECT id_niveau, libelle FROM niveaux");
$all_niveaux = $stmt->fetchAll();
foreach ($all_niveaux as $niv) {
    if (estCrecheOuPrescolaire($niv['libelle'])) { $ids_exclus[] = $niv['id_niveau']; }
}

if (count($ids_exclus) > 0) {
    $placeholders = implode(',', array_fill(0, count($ids_exclus), '?'));
    $stmt = $pdo->prepare("SELECT * FROM niveaux WHERE id_niveau NOT IN ($placeholders) ORDER BY libelle");
    $stmt->execute($ids_exclus);
    $niveaux = $stmt->fetchAll();
} else {
    $stmt = $pdo->query("SELECT * FROM niveaux ORDER BY libelle");
    $niveaux = $stmt->fetchAll();
}

if (count($ids_exclus) > 0) {
    $placeholders = implode(',', array_fill(0, count($ids_exclus), '?'));
    $stmt = $pdo->prepare("SELECT c.*, n.libelle AS niveau_libelle FROM classes c LEFT JOIN niveaux n ON c.id_niveau=n.id_niveau WHERE c.id_niveau NOT IN ($placeholders) ORDER BY n.libelle, c.libelle");
    $stmt->execute($ids_exclus);
    $classes = $stmt->fetchAll();
} else {
    $stmt = $pdo->query("SELECT c.*, n.libelle AS niveau_libelle FROM classes c LEFT JOIN niveaux n ON c.id_niveau=n.id_niveau ORDER BY n.libelle, c.libelle");
    $classes = $stmt->fetchAll();
}

if (count($ids_exclus) > 0) {
    $placeholders = implode(',', array_fill(0, count($ids_exclus), '?'));
    $stmt = $pdo->prepare("
        SELECT m.*, n.libelle AS niveau_libelle, c.libelle AS classe_libelle,
               (SELECT COUNT(*) FROM matieres_classes mc WHERE mc.id_matiere=m.id_matiere) AS nb_classes,
               (SELECT COUNT(*) FROM evaluations ev WHERE ev.id_matiere=m.id_matiere) AS nb_evaluations
        FROM matieres m
        LEFT JOIN niveaux n ON m.id_niveau=n.id_niveau
        LEFT JOIN classes c ON m.id_classe=c.id_classe
        WHERE LOWER(TRIM(m.libelle)) <> 'toutes matières'
          AND (m.id_niveau IS NULL OR m.id_niveau NOT IN ($placeholders))
        ORDER BY n.libelle, c.libelle, m.libelle ASC
    ");
    $stmt->execute($ids_exclus);
    $matieres = $stmt->fetchAll();
} else {
    $stmt = $pdo->query("
        SELECT m.*, n.libelle AS niveau_libelle, c.libelle AS classe_libelle,
               (SELECT COUNT(*) FROM matieres_classes mc WHERE mc.id_matiere=m.id_matiere) AS nb_classes,
               (SELECT COUNT(*) FROM evaluations ev WHERE ev.id_matiere=m.id_matiere) AS nb_evaluations
        FROM matieres m
        LEFT JOIN niveaux n ON m.id_niveau=n.id_niveau
        LEFT JOIN classes c ON m.id_classe=c.id_classe
        WHERE LOWER(TRIM(m.libelle)) <> 'toutes matières'
        ORDER BY n.libelle, c.libelle, m.libelle ASC
    ");
    $matieres = $stmt->fetchAll();
}

$total_matieres = count($matieres);
$coefficient_moyen = $total_matieres > 0
    ? round(array_sum(array_map(fn($m) => (float)$m['coefficient'], $matieres)) / $total_matieres, 2)
    : 0;
$total_non_utilisees = count(array_filter($matieres, fn($m) => (int)$m['nb_classes'] === 0));

$enseignants = $pdo->query("SELECT e.*, n.libelle AS niveau_libelle FROM enseignants e LEFT JOIN niveaux n ON e.id_niveau = n.id_niveau WHERE e.actif = 1 ORDER BY n.libelle, e.nom ASC")->fetchAll();

$matieres_par_niveau = [];
$matieres_sans_cycle = [];

foreach ($niveaux as $niv) {
    $type_niveau = determinerTypeNiveau($niv['libelle']);
    $matieres_par_niveau[$niv['id_niveau']] = [
        'libelle' => $niv['libelle'],
        'type_niveau' => $type_niveau,
        'est_college' => ($type_niveau === 'college'),
        'est_lycee' => ($type_niveau === 'lycee'),
        'matieres' => []
    ];
}

foreach ($matieres as $mat) {
    if (!empty($mat['id_niveau']) && isset($matieres_par_niveau[$mat['id_niveau']])) {
        $matieres_par_niveau[$mat['id_niveau']]['matieres'][] = $mat;
    } else {
        $matieres_sans_cycle[] = $mat;
    }
}

// Messages non lus
$stmt = $pdo->prepare("SELECT COUNT(*) as total FROM messages WHERE id_destinataire = ? AND lu = 0");
$stmt->execute([$_SESSION['user_id']]);
$non_lus = $stmt->fetch()['total'] ?? 0;

// ===== VARIABLES POUR LA SIDEBAR PARTAGÉE =====
$current_page = basename($_SERVER['PHP_SELF']);
$total_actualites = 0;
try { $total_actualites = (int)$pdo->query("SELECT COUNT(*) FROM actualites WHERE publie = 1")->fetchColumn(); } catch (PDOException $e) { $total_actualites = 0; }

$stats = [
    'eleves'       => 0,
    'classes'      => count($classes),
    'personnel'    => 0,
    'enseignants'  => count($enseignants),
    'utilisateurs' => 0,
];

// Récupérer le nombre d'élèves et autres stats
try {
    $stats['eleves'] = (int)$pdo->query("SELECT COUNT(*) FROM eleves WHERE statut = 'ACTIF'")->fetchColumn();
} catch (PDOException $e) {}
?>
<!DOCTYPE html>
<html lang="fr">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title>Gestion des matières - Centre Scolaire Henri Asnath</title>

<link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet">
<link href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.5.1/css/all.min.css" rel="stylesheet">
<link href="https://fonts.googleapis.com/css2?family=Playfair+Display:wght@700;900&family=Inter:wght@300;400;500;600;700;800&display=swap" rel="stylesheet">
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
            <?php include 'sidebar_admin_content.php'; ?>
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
                <div class="d-flex align-items-center justify-content-center rounded-circle flex-shrink-0 fw-bold"
                     style="width: 38px; height: 38px; background: rgba(212, 175, 55, 0.2); color: #D4AF37; border: 1px solid rgba(212, 175, 55, 0.4);">
                    <?= strtoupper(substr($user['prenom'] ?? 'A', 0, 1) . substr($user['nom'] ?? 'U', 0, 1)) ?>
                </div>
                <div class="flex-grow-1 min-w-0">
                    <p class="mb-0 fw-semibold text-white text-truncate" style="font-size: 0.85rem;">
                        <?= htmlspecialchars(($user['prenom'] ?? '') . ' ' . ($user['nom'] ?? 'Utilisateur')) ?>
                    </p>
                    <span class="badge rounded-pill fw-bold text-uppercase"
                          style="background: rgba(212, 175, 55, 0.2); color: #E8C860; font-size: 0.55rem;">
                        <?= htmlspecialchars(str_replace('_', ' ', $role_nom ?: 'Administrateur')) ?>
                    </span>
                </div>
            </div>
        </div>

        <nav class="flex-grow-1 p-3 overflow-auto">
            <?php include 'sidebar_admin_content.php'; ?>
        </nav>

        <div class="p-3 border-top border-white border-opacity-10">
            <a href="logout.php"
               class="d-flex align-items-center gap-2 px-3 py-2 rounded-3 text-decoration-none fw-medium"
               style="color: #FCA5A5; font-size: 0.875rem;">
                <i class="fas fa-right-from-bracket" style="width: 20px; text-align: center;"></i>
                Déconnexion
            </a>
        </div>
    </aside>

    <!-- ============================================================ -->
    <!-- ===== CONTENU PRINCIPAL ===== -->
    <!-- ============================================================ -->
    <main class="flex-grow-1" style="min-width: 0;">
        <style>@media(min-width: 992px){main{ margin-left: 260px !important; }}</style>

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
                            <i class="fas fa-book me-2" style="color: #D4AF37;"></i>
                            Gestion des matières
                        </h4>
                        <p class="text-secondary small mb-0">
                            <i class="fas fa-info-circle me-1" style="color: #D4AF37;"></i>
                            Gérez les matières enseignées (Primaire, Collège, Lycée)
                        </p>
                    </div>
                </div>

                <div class="d-flex align-items-center gap-2 flex-wrap">
                    <button class="btn btn-sm rounded-pill fw-semibold text-white"
                            style="background: linear-gradient(135deg, #D4AF37 0%, #B8941F 100%); border: none; padding: 8px 20px;"
                            data-bs-toggle="modal" data-bs-target="#ajouterModal">
                        <i class="fas fa-plus me-1"></i> Ajouter une matière
                    </button>
                    <a href="logout.php" class="btn btn-sm rounded-pill fw-semibold"
                       style="background: rgba(220, 38, 38, 0.08); color: #DC2626; border: 1px solid rgba(220, 38, 38, 0.15); padding: 8px 18px;">
                        <i class="fas fa-sign-out-alt me-1"></i> Déconnexion
                    </a>
                </div>
            </div>

            <!-- ===== ALERTES ===== -->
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
                <div class="col-6 col-md-4">
                    <div class="card border-0 rounded-4 shadow-sm p-3 h-100 text-center">
                        <div class="d-flex justify-content-center mb-2">
                            <div class="d-flex align-items-center justify-content-center rounded-3"
                                 style="width: 48px; height: 48px; background: rgba(212, 175, 55, 0.15); color: #B8941F; font-size: 1.3rem;">
                                <i class="fas fa-book"></i>
                            </div>
                        </div>
                        <div class="fw-black" style="font-size: 1.85rem; color: #0A2540; letter-spacing: -0.5px;">
                            <?= (int)$total_matieres ?>
                        </div>
                        <div class="small text-secondary fw-semibold">Total matières</div>
                    </div>
                </div>
                <div class="col-6 col-md-4">
                    <div class="card border-0 rounded-4 shadow-sm p-3 h-100 text-center">
                        <div class="d-flex justify-content-center mb-2">
                            <div class="d-flex align-items-center justify-content-center rounded-3"
                                 style="width: 48px; height: 48px; background: rgba(16, 185, 129, 0.12); color: #059669; font-size: 1.3rem;">
                                <i class="fas fa-percentage"></i>
                            </div>
                        </div>
                        <div class="fw-black" style="font-size: 1.85rem; color: #059669; letter-spacing: -0.5px;">
                            <?= htmlspecialchars((string)$coefficient_moyen) ?>
                        </div>
                        <div class="small text-secondary fw-semibold">Coefficient moyen</div>
                    </div>
                </div>
                <div class="col-6 col-md-4">
                    <div class="card border-0 rounded-4 shadow-sm p-3 h-100 text-center">
                        <div class="d-flex justify-content-center mb-2">
                            <div class="d-flex align-items-center justify-content-center rounded-3"
                                 style="width: 48px; height: 48px; background: rgba(220, 38, 38, 0.12); color: #DC2626; font-size: 1.3rem;">
                                <i class="fas fa-circle-exclamation"></i>
                            </div>
                        </div>
                        <div class="fw-black" style="font-size: 1.85rem; color: #DC2626; letter-spacing: -0.5px;">
                            <?= (int)$total_non_utilisees ?>
                        </div>
                        <div class="small text-secondary fw-semibold">Non attribuées</div>
                    </div>
                </div>
            </div>

            <!-- ===== MATIÈRES PAR CYCLE ===== -->
            <div class="card border-0 rounded-4 shadow-sm mb-4">
                <div class="card-body p-4">
                    <div class="d-flex justify-content-between align-items-center mb-3 flex-wrap gap-2">
                        <h6 class="fw-bold mb-0" style="color: #0A2540;">
                            <i class="fas fa-list me-2" style="color: #D4AF37;"></i>
                            Matières par cycle
                        </h6>
                        <span class="badge rounded-pill fw-semibold"
                              style="background: rgba(10, 37, 64, 0.08); color: #0A2540; padding: 6px 14px;">
                            <?= (int)$total_matieres ?> matière(s)
                        </span>
                    </div>

                    <!-- Onglets -->
                    <ul class="nav nav-pills mb-4 flex-wrap gap-2" role="tablist">
                        <?php $premier=true; foreach($matieres_par_niveau as $id_niv=>$groupe): ?>
                        <li class="nav-item" role="presentation">
                            <button class="nav-link fw-semibold rounded-pill <?= $premier?'active':'' ?>"
                                    id="tab-<?= (int)$id_niv ?>"
                                    data-bs-toggle="pill"
                                    data-bs-target="#pane-<?= (int)$id_niv ?>"
                                    type="button" role="tab"
                                    style="<?= $premier ? 'background: linear-gradient(135deg, #D4AF37 0%, #B8941F 100%); color: white; border: none; padding: 8px 20px;' : 'background: white; color: #0A2540; border: 1.5px solid rgba(10, 37, 64, 0.15); padding: 8px 20px;' ?>">
                                <i class="fas fa-layer-group me-1"></i>
                                <?= htmlspecialchars($groupe['libelle']) ?>
                                <span class="badge rounded-pill ms-1"
                                      style="<?= $premier ? 'background: rgba(255,255,255,0.25); color: white;' : 'background: rgba(10, 37, 64, 0.08); color: #0A2540;' ?> font-size: 0.7rem;">
                                    <?= count($groupe['matieres']) ?>
                                </span>
                            </button>
                        </li>
                        <?php $premier=false; endforeach; ?>
                        <?php if(count($matieres_sans_cycle)>0): ?>
                        <li class="nav-item" role="presentation">
                            <button class="nav-link fw-semibold rounded-pill"
                                    id="tab-sanscycle" data-bs-toggle="pill" data-bs-target="#pane-sanscycle"
                                    type="button" role="tab"
                                    style="background: #FEF3C7; color: #92400E; border: none; padding: 8px 20px;">
                                <i class="fas fa-exclamation-triangle me-1"></i>
                                Sans cycle
                                <span class="badge rounded-pill ms-1" style="background: rgba(146, 64, 14, 0.15); color: #92400E; font-size: 0.7rem;">
                                    <?= count($matieres_sans_cycle) ?>
                                </span>
                            </button>
                        </li>
                        <?php endif; ?>
                    </ul>

                    <!-- Contenu des onglets -->
                    <div class="tab-content">
                        <?php $premier=true; foreach($matieres_par_niveau as $id_niv=>$groupe): 
                            $badge_class = $groupe['type_niveau'] ?? 'primaire';
                            $type_affichage = libelleTypeNiveau($groupe['libelle']);
                        ?>
                        <div class="tab-pane fade <?= $premier?'show active':'' ?>" id="pane-<?= (int)$id_niv ?>" role="tabpanel">
                            <?php if(count($groupe['matieres'])>0): ?>
                            <div class="table-responsive">
                                <table class="table table-hover align-middle mb-0">
                                    <thead>
                                        <tr>
                                            <th style="background: #0A2540; color: white; font-size: 0.7rem; text-transform: uppercase; padding: 12px 15px; border: none;">Matière</th>
                                            <th style="background: #0A2540; color: white; font-size: 0.7rem; text-transform: uppercase; padding: 12px 15px; border: none;">Coefficient</th>
                                            <th style="background: #0A2540; color: white; font-size: 0.7rem; text-transform: uppercase; padding: 12px 15px; border: none;">Classe</th>
                                            <th style="background: #0A2540; color: white; font-size: 0.7rem; text-transform: uppercase; padding: 12px 15px; border: none;">Classes</th>
                                            <th style="background: #0A2540; color: white; font-size: 0.7rem; text-transform: uppercase; padding: 12px 15px; border: none;">Évals</th>
                                            <th style="background: #0A2540; color: white; font-size: 0.7rem; text-transform: uppercase; padding: 12px 15px; border: none;">Statut</th>
                                            <th style="background: #0A2540; color: white; font-size: 0.7rem; text-transform: uppercase; padding: 12px 15px; border: none; text-align: right;">Actions</th>
                                        </tr>
                                    </thead>
                                    <tbody>
                                        <?php foreach($groupe['matieres'] as $mat): ?>
                                        <tr>
                                            <td>
                                                <strong style="color: #0A2540;"><?= htmlspecialchars($mat['libelle']) ?></strong>
                                            </td>
                                            <td>
                                                <span class="badge rounded-pill fw-semibold"
                                                      style="background: rgba(212, 175, 55, 0.15); color: #B8941F; font-size: 0.75rem; padding: 5px 14px;">
                                                    <?= htmlspecialchars($mat['coefficient']) ?>
                                                </span>
                                            </td>
                                            <td class="small text-secondary">
                                                <?= htmlspecialchars($mat['classe_libelle'] ?? 'Générale') ?>
                                            </td>
                                            <td class="small text-secondary"><?= (int)$mat['nb_classes'] ?></td>
                                            <td class="small text-secondary"><?= (int)$mat['nb_evaluations'] ?></td>
                                            <td>
                                                <?php if((int)$mat['nb_classes']>0): ?>
                                                    <span class="badge rounded-pill fw-semibold"
                                                          style="background: #DCFCE7; color: #166534; font-size: 0.7rem; padding: 5px 12px;">
                                                        <i class="fas fa-check-circle me-1"></i> En service
                                                    </span>
                                                <?php else: ?>
                                                    <span class="badge rounded-pill fw-semibold"
                                                          style="background: #FEE2E2; color: #991B1B; font-size: 0.7rem; padding: 5px 12px;">
                                                        <i class="fas fa-circle-exclamation me-1"></i> Non utilisée
                                                    </span>
                                                <?php endif; ?>
                                            </td>
                                            <td class="text-end">
                                                <div class="d-inline-flex gap-1">
                                                    <button class="btn btn-sm rounded-3"
                                                            style="background: #DBEAFE; color: #1E40AF; border: none;"
                                                            data-bs-toggle="modal" data-bs-target="#modifierModal"
                                                            data-id="<?= (int)$mat['id_matiere'] ?>"
                                                            data-libelle="<?= htmlspecialchars($mat['libelle'],ENT_QUOTES,'UTF-8') ?>"
                                                            data-coefficient="<?= htmlspecialchars($mat['coefficient'],ENT_QUOTES,'UTF-8') ?>"
                                                            data-niveau="<?= (int)$mat['id_niveau'] ?>"
                                                            data-classe="<?= (int)$mat['id_classe'] ?>"
                                                            title="Modifier">
                                                        <i class="fas fa-edit"></i>
                                                    </button>
                                                    <a href="?supprimer=1&id=<?= (int)$mat['id_matiere'] ?>"
                                                       class="btn btn-sm rounded-3"
                                                       style="background: #FEE2E2; color: #991B1B; border: none;"
                                                       onclick="return confirm('Supprimer définitivement cette matière ?')"
                                                       title="Supprimer">
                                                        <i class="fas fa-trash"></i>
                                                    </a>
                                                </div>
                                            </td>
                                        </tr>
                                        <?php endforeach; ?>
                                    </tbody>
                                </table>
                            </div>
                            <?php else: ?>
                            <div class="text-center py-5">
                                <i class="fas fa-book" style="font-size: 3rem; color: #CBD5E1;"></i>
                                <h6 class="mt-3 fw-bold" style="color: #0A2540;">Aucune matière dans ce cycle</h6>
                                <p class="text-secondary small mb-0">Commencez par ajouter une matière</p>
                            </div>
                            <?php endif; ?>
                        </div>
                        <?php $premier=false; endforeach; ?>

                        <?php if(count($matieres_sans_cycle)>0): ?>
                        <div class="tab-pane fade" id="pane-sanscycle" role="tabpanel">
                            <div class="alert border-0 rounded-4 d-flex align-items-center mb-3"
                                 style="background: #FEF3C7; color: #92400E; border-left: 4px solid #F59E0B !important;">
                                <i class="fas fa-exclamation-triangle me-2"></i>
                                <span class="small fw-medium">
                                    Ces matières ont été créées avant la mise en place de la gestion par cycle. Modifiez-les pour leur attribuer un cycle.
                                </span>
                            </div>
                            <div class="table-responsive">
                                <table class="table table-hover align-middle mb-0">
                                    <thead>
                                        <tr>
                                            <th style="background: #0A2540; color: white; font-size: 0.7rem; text-transform: uppercase; padding: 12px 15px; border: none;">Matière</th>
                                            <th style="background: #0A2540; color: white; font-size: 0.7rem; text-transform: uppercase; padding: 12px 15px; border: none;">Coefficient</th>
                                            <th style="background: #0A2540; color: white; font-size: 0.7rem; text-transform: uppercase; padding: 12px 15px; border: none; text-align: right;">Actions</th>
                                        </tr>
                                    </thead>
                                    <tbody>
                                        <?php foreach($matieres_sans_cycle as $mat): ?>
                                        <tr>
                                            <td><strong style="color: #0A2540;"><?= htmlspecialchars($mat['libelle']) ?></strong></td>
                                            <td>
                                                <span class="badge rounded-pill fw-semibold"
                                                      style="background: rgba(212, 175, 55, 0.15); color: #B8941F; font-size: 0.75rem; padding: 5px 14px;">
                                                    <?= htmlspecialchars($mat['coefficient']) ?>
                                                </span>
                                            </td>
                                            <td class="text-end">
                                                <button class="btn btn-sm rounded-3"
                                                        style="background: #DBEAFE; color: #1E40AF; border: none;"
                                                        data-bs-toggle="modal" data-bs-target="#modifierModal"
                                                        data-id="<?= (int)$mat['id_matiere'] ?>"
                                                        data-libelle="<?= htmlspecialchars($mat['libelle'],ENT_QUOTES,'UTF-8') ?>"
                                                        data-coefficient="<?= htmlspecialchars($mat['coefficient'],ENT_QUOTES,'UTF-8') ?>"
                                                        data-niveau=""
                                                        data-classe="">
                                                    <i class="fas fa-edit me-1"></i> Attribuer un cycle
                                                </button>
                                            </td>
                                        </tr>
                                        <?php endforeach; ?>
                                    </tbody>
                                </table>
                            </div>
                        </div>
                        <?php endif; ?>
                    </div>
                </div>
            </div>

            <!-- ===== FOOTER ===== -->
            <div class="text-center text-secondary py-4 mt-4 border-top">
                <small>&copy; <?= date('Y') ?> Centre Scolaire Henri Asnath — Tous droits réservés</small>
            </div>

        </div>
    </main>
</div>

<!-- ============================================================ -->
<!-- ===== MODAL AJOUTER ===== -->
<!-- ============================================================ -->
<div class="modal fade" id="ajouterModal" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered modal-lg modal-dialog-scrollable">
        <div class="modal-content border-0 rounded-4 shadow">
            <div class="modal-header border-bottom" style="border-color: #E2E8F0 !important;">
                <h5 class="modal-title fw-bold" style="color: #0A2540; font-family: 'Playfair Display', serif;">
                    <i class="fas fa-plus-circle me-2" style="color: #D4AF37;"></i> Ajouter une matière
                </h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
            </div>
            <form method="POST">
                <div class="modal-body">
                    <input type="hidden" name="action" value="ajouter_matiere">

                    <div class="row g-3">
                        <div class="col-md-6">
                            <label class="form-label fw-semibold small text-uppercase" style="color: #0A2540; letter-spacing: 0.05em;">
                                <i class="fas fa-layer-group me-1"></i> Cycle <span class="text-danger">*</span>
                            </label>
                            <select name="id_niveau" class="form-select rounded-3 border-0 shadow-sm"
                                    style="padding: 10px 14px; background: #F8FAFC;" required>
                                <option value="">-- Sélectionner un cycle --</option>
                                <?php foreach($niveaux as $niv): 
                                    $type_aff = libelleTypeNiveau($niv['libelle']);
                                ?>
                                <option value="<?= (int)$niv['id_niveau'] ?>">
                                    <?= htmlspecialchars($niv['libelle']) ?> (<?= htmlspecialchars($type_aff) ?>)
                                </option>
                                <?php endforeach; ?>
                            </select>
                        </div>

                        <div class="col-md-6">
                            <label class="form-label fw-semibold small text-uppercase" style="color: #0A2540; letter-spacing: 0.05em;">
                                <i class="fas fa-school me-1"></i> Classe (optionnel)
                            </label>
                            <select name="id_classe" class="form-select rounded-3 border-0 shadow-sm"
                                    style="padding: 10px 14px; background: #F8FAFC;">
                                <option value="">-- Toutes les classes du cycle --</option>
                                <?php foreach($classes as $classe): ?>
                                <option value="<?= (int)$classe['id_classe'] ?>" data-niveau="<?= (int)$classe['id_niveau'] ?>">
                                    <?= htmlspecialchars($classe['libelle']) ?> (<?= htmlspecialchars($classe['niveau_libelle'] ?? '') ?>)
                                </option>
                                <?php endforeach; ?>
                            </select>
                            <small class="text-secondary d-block mt-1">Laissez vide pour une matière commune</small>
                        </div>

                        <div class="col-md-6">
                            <label class="form-label fw-semibold small text-uppercase" style="color: #0A2540; letter-spacing: 0.05em;">
                                <i class="fas fa-book me-1"></i> Nom <span class="text-danger">*</span>
                            </label>
                            <input type="text" name="libelle" class="form-control rounded-3 border-0 shadow-sm"
                                   style="padding: 10px 14px; background: #F8FAFC;"
                                   placeholder="Ex: Mathématiques" required>
                        </div>

                        <div class="col-md-6">
                            <label class="form-label fw-semibold small text-uppercase" style="color: #0A2540; letter-spacing: 0.05em;">
                                <i class="fas fa-percentage me-1"></i> Coefficient <span class="text-danger">*</span>
                            </label>
                            <input type="number" name="coefficient" class="form-control rounded-3 border-0 shadow-sm"
                                   style="padding: 10px 14px; background: #F8FAFC;"
                                   step="0.01" min="0.01" placeholder="1.00" required>
                        </div>
                    </div>
                </div>
                <div class="modal-footer border-top" style="border-color: #E2E8F0 !important;">
                    <button type="button" class="btn rounded-pill fw-semibold" data-bs-dismiss="modal"
                            style="background: rgba(10, 37, 64, 0.08); color: #0A2540; border: none; padding: 10px 20px;">
                        Annuler
                    </button>
                    <button type="submit" class="btn rounded-pill fw-semibold"
                            style="background: linear-gradient(135deg, #D4AF37 0%, #B8941F 100%); color: white; border: none; padding: 10px 24px;">
                        <i class="fas fa-save me-1"></i> Ajouter
                    </button>
                </div>
            </form>
        </div>
    </div>
</div>

<!-- ============================================================ -->
<!-- ===== MODAL MODIFIER ===== -->
<!-- ============================================================ -->
<div class="modal fade" id="modifierModal" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered modal-lg modal-dialog-scrollable">
        <div class="modal-content border-0 rounded-4 shadow">
            <div class="modal-header border-bottom" style="border-color: #E2E8F0 !important;">
                <h5 class="modal-title fw-bold" style="color: #0A2540; font-family: 'Playfair Display', serif;">
                    <i class="fas fa-edit me-2" style="color: #D4AF37;"></i> Modifier une matière
                </h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
            </div>
            <form method="POST">
                <div class="modal-body">
                    <input type="hidden" name="action" value="modifier_matiere">
                    <input type="hidden" name="id_matiere" id="edit-id">

                    <div class="row g-3">
                        <div class="col-md-6">
                            <label class="form-label fw-semibold small text-uppercase" style="color: #0A2540; letter-spacing: 0.05em;">
                                <i class="fas fa-layer-group me-1"></i> Cycle <span class="text-danger">*</span>
                            </label>
                            <select name="id_niveau" id="edit-niveau" class="form-select rounded-3 border-0 shadow-sm"
                                    style="padding: 10px 14px; background: #F8FAFC;" required>
                                <option value="">-- Sélectionner un cycle --</option>
                                <?php foreach($niveaux as $niv): 
                                    $type_aff = libelleTypeNiveau($niv['libelle']);
                                ?>
                                <option value="<?= (int)$niv['id_niveau'] ?>">
                                    <?= htmlspecialchars($niv['libelle']) ?> (<?= htmlspecialchars($type_aff) ?>)
                                </option>
                                <?php endforeach; ?>
                            </select>
                        </div>

                        <div class="col-md-6">
                            <label class="form-label fw-semibold small text-uppercase" style="color: #0A2540; letter-spacing: 0.05em;">
                                <i class="fas fa-school me-1"></i> Classe (optionnel)
                            </label>
                            <select name="id_classe" id="edit-classe" class="form-select rounded-3 border-0 shadow-sm"
                                    style="padding: 10px 14px; background: #F8FAFC;">
                                <option value="">-- Toutes les classes du cycle --</option>
                                <?php foreach($classes as $classe): ?>
                                <option value="<?= (int)$classe['id_classe'] ?>" data-niveau="<?= (int)$classe['id_niveau'] ?>">
                                    <?= htmlspecialchars($classe['libelle']) ?> (<?= htmlspecialchars($classe['niveau_libelle'] ?? '') ?>)
                                </option>
                                <?php endforeach; ?>
                            </select>
                            <small class="text-secondary d-block mt-1">Laissez vide pour une matière commune</small>
                        </div>

                        <div class="col-md-6">
                            <label class="form-label fw-semibold small text-uppercase" style="color: #0A2540; letter-spacing: 0.05em;">
                                <i class="fas fa-book me-1"></i> Nom <span class="text-danger">*</span>
                            </label>
                            <input type="text" name="libelle" id="edit-libelle" class="form-control rounded-3 border-0 shadow-sm"
                                   style="padding: 10px 14px; background: #F8FAFC;" required>
                        </div>

                        <div class="col-md-6">
                            <label class="form-label fw-semibold small text-uppercase" style="color: #0A2540; letter-spacing: 0.05em;">
                                <i class="fas fa-percentage me-1"></i> Coefficient <span class="text-danger">*</span>
                            </label>
                            <input type="number" name="coefficient" id="edit-coefficient" class="form-control rounded-3 border-0 shadow-sm"
                                   style="padding: 10px 14px; background: #F8FAFC;" step="0.01" min="0.01" required>
                        </div>
                    </div>
                </div>
                <div class="modal-footer border-top" style="border-color: #E2E8F0 !important;">
                    <button type="button" class="btn rounded-pill fw-semibold" data-bs-dismiss="modal"
                            style="background: rgba(10, 37, 64, 0.08); color: #0A2540; border: none; padding: 10px 20px;">
                        Annuler
                    </button>
                    <button type="submit" class="btn rounded-pill fw-semibold"
                            style="background: linear-gradient(135deg, #D4AF37 0%, #B8941F 100%); color: white; border: none; padding: 10px 24px;">
                        <i class="fas fa-save me-1"></i> Enregistrer
                    </button>
                </div>
            </form>
        </div>
    </div>
</div>

<!-- ===== BOOTSTRAP JS ===== -->
<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/js/bootstrap.bundle.min.js"></script>

<script>
// ===== FILTRER LES CLASSES PAR NIVEAU =====
document.querySelectorAll('select[name="id_niveau"], #edit-niveau').forEach(select => {
    select.addEventListener('change', function() {
        const niveauId = this.value;
        const form = this.closest('form');
        const classeSelect = form ? form.querySelector('select[name="id_classe"], #edit-classe') : null;
        if (classeSelect) {
            classeSelect.querySelectorAll('option').forEach(opt => {
                if (opt.value === '') {
                    opt.style.display = '';
                } else {
                    const optNiveau = opt.dataset.niveau;
                    opt.style.display = (optNiveau === niveauId || niveauId === '') ? '' : 'none';
                }
            });
            const firstVisible = classeSelect.querySelector('option:not([style*="display: none"])');
            if (firstVisible) classeSelect.value = firstVisible.value;
        }
    });
});

// ===== MODAL MODIFICATION =====
const modifierModal = document.getElementById('modifierModal');
modifierModal?.addEventListener('show.bs.modal', function(event) {
    const button = event.relatedTarget;
    if (!button) return;
    document.getElementById('edit-id').value = button.dataset.id || '';
    document.getElementById('edit-libelle').value = button.dataset.libelle || '';
    document.getElementById('edit-coefficient').value = button.dataset.coefficient || '';
    document.getElementById('edit-niveau').value = button.dataset.niveau || '';
    document.getElementById('edit-classe').value = button.dataset.classe || '';

    const niveauSelect = document.getElementById('edit-niveau');
    const eventChange = new Event('change');
    niveauSelect.dispatchEvent(eventChange);
});

// ===== PERSISTANCE DE L'ONGLET ACTIF =====
document.querySelectorAll('.nav-pills .nav-link').forEach(tab => {
    tab.addEventListener('shown.bs.tab', function(e) {
        sessionStorage.setItem('activeTabMatieres', this.id);
    });
});

const activeTabId = sessionStorage.getItem('activeTabMatieres');
if (activeTabId) {
    const tabToActivate = document.getElementById(activeTabId);
    if (tabToActivate) {
        const tabInstance = new bootstrap.Tab(tabToActivate);
        tabInstance.show();
    }
}
</script>

</body>
</html>