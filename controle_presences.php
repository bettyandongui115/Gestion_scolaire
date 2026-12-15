<?php
// controle_presences.php - Contrôle des présences par l'enseignant
session_start();

if(!isset($_SESSION['user_id'])) {
    header('Location: login.php');
    exit;
}

require_once 'database.php';

// ===== DÉTERMINER LE TYPE D'UTILISATEUR =====
$type_utilisateur = $_SESSION['type_utilisateur'] ?? '';
$role_nom = $_SESSION['role_nom'] ?? '';
$user_id = $_SESSION['user_id'];

$acces_autorise = false;
$est_enseignant = false;
$enseignant_data = null;

if($type_utilisateur == 'enseignant') {
    $stmt = $pdo->prepare("
        SELECT e.*, r.nom_role, nv.libelle as niveau_libelle
        FROM enseignants e
        LEFT JOIN roles r ON e.id_role = r.id_role
        LEFT JOIN niveaux nv ON e.id_niveau = nv.id_niveau
        WHERE e.id_enseignant = ? AND e.actif = 1
    ");
    $stmt->execute([$user_id]);
    $enseignant = $stmt->fetch();
    
    if($enseignant) {
        $acces_autorise = true;
        $est_enseignant = true;
        $_SESSION['nom'] = $enseignant['nom'];
        $_SESSION['prenom'] = $enseignant['prenom'];
        $_SESSION['role_nom'] = $enseignant['nom_role'] ?? 'ENSEIGNANT';
        $_SESSION['enseignant_id'] = $enseignant['id_enseignant'];
        $enseignant_data = $enseignant;
    }
} elseif($type_utilisateur == 'personnel') {
    $stmt = $pdo->prepare("
        SELECT p.*, r.nom_role
        FROM personnel_administratif p
        LEFT JOIN roles r ON p.id_role = r.id_role
        WHERE p.id_personnel = ? AND p.actif = 1
    ");
    $stmt->execute([$user_id]);
    $personnel = $stmt->fetch();
    
    if($personnel && in_array($personnel['nom_role'], ['RESPONSABLE_PEDAGOGIQUE', 'DIRECTEUR_ETUDES', 'PROMOTEUR', 'DG', 'DGA'])) {
        $acces_autorise = true;
        $_SESSION['nom'] = $personnel['nom'];
        $_SESSION['prenom'] = $personnel['prenom'];
        $_SESSION['role_nom'] = $personnel['nom_role'];
    }
}

if(!$acces_autorise) {
    header('Location: acces_refuse.php');
    exit;
}

// ===== DÉTERMINER LE CYCLE =====
$cycle_enseignant = null;
$cycle_libelle = '';
$cycle_couleur = '';
$cycle_icone = '';

if($est_enseignant) {
    $niveau_libelle = $enseignant_data['niveau_libelle'] ?? '';
    
    if($niveau_libelle) {
        $libelle = strtolower($niveau_libelle);
        
        if(strpos($libelle, 'crèche') !== false || strpos($libelle, 'creche') !== false || strpos($libelle, 'bébé') !== false || strpos($libelle, 'bebe') !== false) {
            $cycle_enseignant = 'creche';
            $cycle_libelle = 'Crèche';
            $cycle_couleur = '#9C27B0';
            $cycle_icone = 'fa-baby';
        } elseif(strpos($libelle, 'préscolaire') !== false || strpos($libelle, 'prescolaire') !== false || strpos($libelle, 'maternelle') !== false) {
            $cycle_enseignant = 'prescolaire';
            $cycle_libelle = 'Préscolaire';
            $cycle_couleur = '#FF6B6B';
            $cycle_icone = 'fa-child';
        } elseif(strpos($libelle, 'collège') !== false || strpos($libelle, 'college') !== false || preg_match('/^(6e|5e|4e|3e|6ème|5ème|4ème|3ème)\b/iu', $niveau_libelle)) {
            $cycle_enseignant = 'college';
            $cycle_libelle = 'Collège';
            $cycle_couleur = '#2196F3';
            $cycle_icone = 'fa-university';
        } else {
            $cycle_enseignant = 'primaire';
            $cycle_libelle = 'Primaire';
            $cycle_couleur = '#4CAF50';
            $cycle_icone = 'fa-book-reader';
        }
    }
}

if(!$cycle_enseignant) {
    $cycle_enseignant = 'primaire';
    $cycle_libelle = 'Primaire';
    $cycle_couleur = '#4CAF50';
    $cycle_icone = 'fa-book-reader';
}

// ===== RÉCUPÉRER L'ANNÉE SCOLAIRE ACTIVE =====
$stmt = $pdo->query("SELECT * FROM annees_scolaires WHERE active = 1");
$annee_active = $stmt->fetch();
$id_annee_active = $annee_active['id_annee'] ?? 0;

// ===== TRAITEMENT DES FORMULAIRES =====
$message = '';
$erreur = '';
$rapport_envoye = false;
$pdf_genere_url = '';

if($_SERVER['REQUEST_METHOD'] == 'POST') {
    if(isset($_POST['action'])) {
        // ===== ENREGISTREMENT DES PRÉSENCES =====
        if($_POST['action'] == 'enregistrer_presences') {
            $date_jour = $_POST['date_jour'] ?? date('Y-m-d');
            $id_classe = (int)$_POST['id_classe'];
            $id_matiere = (int)$_POST['id_matiere'];
            
            if($id_classe <= 0 || $id_matiere <= 0) {
                $erreur = 'Veuillez sélectionner une classe et une matière.';
            } else {
                try {
                    $stmt = $pdo->prepare("
                        SELECT e.id_eleve
                        FROM eleves e
                        JOIN inscriptions i ON e.id_eleve = i.id_eleve
                        WHERE i.id_classe = ? AND i.id_annee = ? AND e.statut = 'ACTIF'
                    ");
                    $stmt->execute([$id_classe, $id_annee_active]);
                    $eleves = $stmt->fetchAll();
                    
                    if(empty($eleves)) {
                        $erreur = 'Aucun élève inscrit dans cette classe.';
                    } else {
                        $pdo->beginTransaction();
                        
                        $stmt = $pdo->prepare("
                            DELETE FROM presences_eleves 
                            WHERE id_classe = ? AND id_matiere = ? AND date_jour = ?
                        ");
                        $stmt->execute([$id_classe, $id_matiere, $date_jour]);
                        
                        foreach($eleves as $eleve) {
                            $statut = $_POST['presence_' . $eleve['id_eleve']] ?? 'ABSENT';
                            $motif = $_POST['motif_' . $eleve['id_eleve']] ?? '';
                            
                            $stmt = $pdo->prepare("
                                INSERT INTO presences_eleves (id_eleve, id_classe, id_matiere, id_enseignant, date_jour, statut, motif, saisi_par)
                                VALUES (?, ?, ?, ?, ?, ?, ?, ?)
                            ");
                            $stmt->execute([
                                $eleve['id_eleve'],
                                $id_classe,
                                $id_matiere,
                                $enseignant_data['id_enseignant'] ?? null,
                                $date_jour,
                                $statut,
                                $motif,
                                $user_id
                            ]);
                        }
                        
                        $pdo->commit();
                        $message = 'Présences enregistrées avec succès pour le ' . date('d/m/Y', strtotime($date_jour));
                    }
                } catch(PDOException $e) {
                    if ($pdo->inTransaction()) $pdo->rollBack();
                    $erreur = 'Erreur lors de l\'enregistrement : ' . $e->getMessage();
                }
            }
        }
        
        // ===== ENVOI DU RAPPORT AVEC PDF =====
        if($_POST['action'] == 'envoyer_rapport') {
            $date_rapport = $_POST['date_rapport'] ?? $_POST['date_jour'] ?? date('Y-m-d');
            
            if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $date_rapport)) {
                $date_rapport = date('Y-m-d');
            }
            
            $id_classe = (int)$_POST['id_classe'];
            $id_matiere = (int)$_POST['id_matiere'];
            
            if($id_classe <= 0) {
                $erreur = 'Veuillez sélectionner une classe.';
            } else {
                try {
                    $cycle_normalise = strtoupper(strtr($cycle_libelle, [
                        'é' => 'e', 'è' => 'e', 'ê' => 'e', 'ë' => 'e',
                        'É' => 'E', 'È' => 'E', 'Ê' => 'E', 'Ë' => 'E',
                    ]));
                    $stmt = $pdo->prepare("
                        SELECT p.id_personnel, p.nom, p.prenom
                        FROM personnel_administratif p
                        JOIN roles r ON p.id_role = r.id_role
                        WHERE r.nom_role = 'RESPONSABLE_PEDAGOGIQUE'
                          AND p.actif = 1
                          AND UPPER(TRIM(p.cycle)) = ?
                        LIMIT 1
                    ");
                    $stmt->execute([$cycle_normalise]);
                    $responsable = $stmt->fetch();
                    
                    if(!$responsable) {
                        $erreur = "Aucun responsable pédagogique actif trouvé pour le cycle \"$cycle_libelle\".";
                    } else {
                        $get_backup = $_GET;
                        
                        $_GET['id_classe']  = $id_classe;
                        $_GET['id_matiere'] = $id_matiere;
                        $_GET['date']       = $date_rapport;
                        $_GET['date_jour']  = $date_rapport;
                        $_GET['cycle']      = $cycle_libelle;
                        $_GET['mode']       = 'save_only';
                        
                        ob_start();
                        include 'generer_rapport_pdf.php';
                        $json_pdf = ob_get_clean();
                        
                        $_GET = $get_backup;
                        
                        $resultat_pdf = json_decode($json_pdf, true);
                        
                        if (empty($resultat_pdf['chemin'])) {
                            throw new Exception('Erreur génération PDF : ' . strip_tags($json_pdf));
                        }
                        
                        $chemin_pdf_web = $resultat_pdf['chemin'];
                        $nom_pdf = $resultat_pdf['nom'] ?? basename($chemin_pdf_web);
                        $pdf_genere_url = $chemin_pdf_web;
                        
                        $chemin_pdf_disque = __DIR__ . '/' . $chemin_pdf_web;
                        $taille_pdf = is_file($chemin_pdf_disque) ? filesize($chemin_pdf_disque) : null;
                        
                        $stmt = $pdo->prepare("SELECT libelle FROM classes WHERE id_classe = ?");
                        $stmt->execute([$id_classe]);
                        $classe_libelle = $stmt->fetchColumn() ?: 'Classe';
                        
                        $matiere_libelle = '';
                        if ($id_matiere > 0) {
                            $stmt = $pdo->prepare("SELECT libelle FROM matieres WHERE id_matiere = ?");
                            $stmt->execute([$id_matiere]);
                            $matiere_libelle = $stmt->fetchColumn() ?: '';
                        }
                        
                        if ($id_matiere > 0) {
                            $stmt = $pdo->prepare("
                                SELECT 
                                    COUNT(CASE WHEN statut = 'PRESENT' THEN 1 END) as presents,
                                    COUNT(CASE WHEN statut = 'ABSENT' THEN 1 END) as absents,
                                    COUNT(CASE WHEN statut = 'RETARD' THEN 1 END) as retards,
                                    COUNT(CASE WHEN statut = 'ABSENT_JUSTIFIE' THEN 1 END) as justifies,
                                    COUNT(*) as total
                                FROM presences_eleves
                                WHERE id_classe = ? AND id_matiere = ? AND date_jour = ?
                            ");
                            $stmt->execute([$id_classe, $id_matiere, $date_rapport]);
                        } else {
                            $stmt = $pdo->prepare("
                                SELECT 
                                    COUNT(CASE WHEN statut = 'PRESENT' THEN 1 END) as presents,
                                    COUNT(CASE WHEN statut = 'ABSENT' THEN 1 END) as absents,
                                    COUNT(CASE WHEN statut = 'RETARD' THEN 1 END) as retards,
                                    COUNT(CASE WHEN statut = 'ABSENT_JUSTIFIE' THEN 1 END) as justifies,
                                    COUNT(*) as total
                                FROM presences_eleves
                                WHERE id_classe = ? AND date_jour = ?
                            ");
                            $stmt->execute([$id_classe, $date_rapport]);
                        }
                        $stats = $stmt->fetch();
                        $taux = ($stats['total'] > 0) ? round(($stats['presents'] / $stats['total']) * 100, 1) : 0;
                        
                        $contenu  = "RAPPORT DE PRÉSENCES\n";
                        $contenu .= "━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━\n\n";
                        $contenu .= "Bonjour " . $responsable['prenom'] . " " . $responsable['nom'] . ",\n\n";
                        $contenu .= "Veuillez trouver ci-joint le rapport de présences détaillé.\n\n";
                        $contenu .= "INFORMATIONS\n";
                        $contenu .= "   • Cycle     : " . $cycle_libelle . "\n";
                        $contenu .= "   • Classe    : " . $classe_libelle . "\n";
                        if ($matiere_libelle) {
                            $contenu .= "   • Matière   : " . $matiere_libelle . "\n";
                        }
                        $contenu .= "   • Date      : " . date('d/m/Y', strtotime($date_rapport)) . "\n\n";
                        $contenu .= "SYNTHÈSE\n";
                        $contenu .= "   Présents          : " . $stats['presents'] . "\n";
                        $contenu .= "   Absents           : " . $stats['absents'] . "\n";
                        $contenu .= "   Retards           : " . $stats['retards'] . "\n";
                        $contenu .= "   Absents justifiés : " . $stats['justifies'] . "\n";
                        $contenu .= "   Taux de présence  : " . $taux . "%\n\n";
                        $contenu .= "Le rapport détaillé (PDF) est joint à ce message.\n\n";
                        $contenu .= "Cordialement,\n";
                        $contenu .= $_SESSION['prenom'] . ' ' . $_SESSION['nom'] . "\n";
                        $contenu .= "Enseignant — Cycle " . $cycle_libelle . "\n";
                        $contenu .= "Envoyé le " . date('d/m/Y à H:i');
                        
                        $stmt = $pdo->prepare("
                            INSERT INTO messages 
                                (id_parent, type_expediteur, expediteur, id_destinataire, type_destinataire,
                                 contenu, fichier_nom, fichier_chemin, fichier_taille, fichier_type, date_envoi, lu)
                            VALUES 
                                (?, 'enseignant', 'DESTINATAIRE', ?, 'personnel', ?, ?, ?, ?, ?, NOW(), 0)
                        ");
                        $stmt->execute([
                            $user_id,
                            $responsable['id_personnel'],
                            $contenu,
                            $nom_pdf,
                            $chemin_pdf_web,
                            $taille_pdf,
                            'application/pdf'
                        ]);
                        
                        $rapport_envoye = true;
                        $message = 'Rapport PDF envoyé à ' . $responsable['prenom'] . ' ' . $responsable['nom'] . ' avec succès !';
                    }
                } catch(Throwable $e) {
                    $erreur = 'Erreur lors de l\'envoi du rapport : ' . $e->getMessage();
                }
            }
        }
    }
}

// ===== RÉCUPÉRER LES DONNÉES =====
if($est_enseignant) {
    $stmt = $pdo->prepare("
        SELECT DISTINCT c.id_classe, c.libelle
        FROM matieres_classes mc
        JOIN classes c ON mc.id_classe = c.id_classe
        WHERE mc.id_enseignant = ?
        ORDER BY c.libelle
    ");
    $stmt->execute([$enseignant_data['id_enseignant']]);
    $classes = $stmt->fetchAll();
} else {
    $cycle_condition = "";
    if($cycle_enseignant == 'creche') {
        $cycle_condition = "AND (nv.libelle LIKE '%CRÈCHE%' OR nv.libelle LIKE '%CRECHE%' OR nv.libelle LIKE '%BÉBÉ%' OR nv.libelle LIKE '%BEBE%')";
    } elseif($cycle_enseignant == 'prescolaire') {
        $cycle_condition = "AND (nv.libelle LIKE '%PETITE%' OR nv.libelle LIKE '%MOYENNE%' OR nv.libelle LIKE '%GRANDE%' OR nv.libelle LIKE '%PRÉSCOLAIRE%' OR nv.libelle LIKE '%PRESCOLAIRE%' OR nv.libelle LIKE '%MATERNELLE%')";
    } elseif($cycle_enseignant == 'college') {
        $cycle_condition = "AND (nv.libelle LIKE '%6EME%' OR nv.libelle LIKE '%5EME%' OR nv.libelle LIKE '%4EME%' OR nv.libelle LIKE '%3EME%' OR nv.libelle LIKE '%COLLÈGE%' OR nv.libelle LIKE '%COLLEGE%')";
    } else {
        $cycle_condition = "AND (nv.libelle LIKE '%CP%' OR nv.libelle LIKE '%CE1%' OR nv.libelle LIKE '%CE2%' OR nv.libelle LIKE '%CM1%' OR nv.libelle LIKE '%CM2%' OR nv.libelle LIKE '%PRIMAIRE%')";
    }
    
    $stmt = $pdo->prepare("
        SELECT c.id_classe, c.libelle
        FROM classes c
        JOIN niveaux nv ON c.id_niveau = nv.id_niveau
        WHERE 1=1 $cycle_condition
        ORDER BY c.libelle
    ");
    $stmt->execute();
    $classes = $stmt->fetchAll();
}

if($est_enseignant) {
    $stmt = $pdo->prepare("
        SELECT DISTINCT m.id_matiere, m.libelle
        FROM matieres_classes mc
        JOIN matieres m ON mc.id_matiere = m.id_matiere
        WHERE mc.id_enseignant = ?
        ORDER BY m.libelle
    ");
    $stmt->execute([$enseignant_data['id_enseignant']]);
    $matieres = $stmt->fetchAll();
} else {
    $cycle_condition = "";
    if($cycle_enseignant == 'creche') {
        $cycle_condition = "AND (nv.libelle LIKE '%CRÈCHE%' OR nv.libelle LIKE '%CRECHE%' OR nv.libelle LIKE '%BÉBÉ%' OR nv.libelle LIKE '%BEBE%')";
    } elseif($cycle_enseignant == 'prescolaire') {
        $cycle_condition = "AND (nv.libelle LIKE '%PETITE%' OR nv.libelle LIKE '%MOYENNE%' OR nv.libelle LIKE '%GRANDE%' OR nv.libelle LIKE '%PRÉSCOLAIRE%' OR nv.libelle LIKE '%PRESCOLAIRE%' OR nv.libelle LIKE '%MATERNELLE%')";
    } elseif($cycle_enseignant == 'college') {
        $cycle_condition = "AND (nv.libelle LIKE '%6EME%' OR nv.libelle LIKE '%5EME%' OR nv.libelle LIKE '%4EME%' OR nv.libelle LIKE '%3EME%' OR nv.libelle LIKE '%COLLÈGE%' OR nv.libelle LIKE '%COLLEGE%')";
    } else {
        $cycle_condition = "AND (nv.libelle LIKE '%CP%' OR nv.libelle LIKE '%CE1%' OR nv.libelle LIKE '%CE2%' OR nv.libelle LIKE '%CM1%' OR nv.libelle LIKE '%CM2%' OR nv.libelle LIKE '%PRIMAIRE%')";
    }
    
    $stmt = $pdo->prepare("
        SELECT DISTINCT m.id_matiere, m.libelle
        FROM matieres m
        JOIN matieres_classes mc ON m.id_matiere = mc.id_matiere
        JOIN classes c ON mc.id_classe = c.id_classe
        JOIN niveaux nv ON c.id_niveau = nv.id_niveau
        WHERE 1=1 $cycle_condition
        ORDER BY m.libelle
    ");
    $stmt->execute();
    $matieres = $stmt->fetchAll();
}

$id_classe_selected = (int)($_GET['id_classe'] ?? ($classes[0]['id_classe'] ?? 0));
$id_matiere_selected = (int)($_GET['id_matiere'] ?? ($matieres[0]['id_matiere'] ?? 0));
$date_selected = $_GET['date'] ?? date('Y-m-d');

$eleves_liste = [];
if($id_classe_selected > 0) {
    $stmt = $pdo->prepare("
        SELECT e.id_eleve, e.nom, e.prenom, e.matricule,
               DATE_FORMAT(e.date_naissance, '%d/%m/%Y') as date_naissance
        FROM eleves e
        JOIN inscriptions i ON e.id_eleve = i.id_eleve
        WHERE i.id_classe = ? AND i.id_annee = ? AND e.statut = 'ACTIF'
        ORDER BY e.nom, e.prenom
    ");
    $stmt->execute([$id_classe_selected, $id_annee_active]);
    $eleves_liste = $stmt->fetchAll();
}

$presences_existantes = [];
if($id_classe_selected > 0 && $id_matiere_selected > 0) {
    $stmt = $pdo->prepare("
        SELECT p.*
        FROM presences_eleves p
        WHERE p.id_classe = ? AND p.id_matiere = ? AND p.date_jour = ?
    ");
    $stmt->execute([$id_classe_selected, $id_matiere_selected, $date_selected]);
    $presences = $stmt->fetchAll();
    
    foreach($presences as $p) {
        $presences_existantes[$p['id_eleve']] = $p;
    }
}

$stats_presences = [];
$total_eleves = count($eleves_liste);
$stats_presences['total'] = $total_eleves;
$stats_presences['present'] = 0;
$stats_presences['absent'] = 0;
$stats_presences['retard'] = 0;
$stats_presences['absent_justifie'] = 0;

foreach($eleves_liste as $eleve) {
    if(isset($presences_existantes[$eleve['id_eleve']])) {
        $statut = $presences_existantes[$eleve['id_eleve']]['statut'];
        if($statut == 'PRESENT') $stats_presences['present']++;
        elseif($statut == 'ABSENT') $stats_presences['absent']++;
        elseif($statut == 'RETARD') $stats_presences['retard']++;
        elseif($statut == 'ABSENT_JUSTIFIE') $stats_presences['absent_justifie']++;
    }
}

// Messages non lus
$stmt = $pdo->prepare("SELECT COUNT(*) as total FROM messages WHERE id_destinataire = ? AND lu = 0");
$stmt->execute([$user_id]);
$non_lus = $stmt->fetch()['total'] ?? 0;
?>
<!DOCTYPE html>
<html lang="fr">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Contrôle des présences - <?= htmlspecialchars($cycle_libelle) ?> - Centre Scolaire Henri Asnath</title>

    <!-- ===== BOOTSTRAP 5 ===== -->
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet">

    <!-- ===== FONT AWESOME ===== -->
    <link href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.5.1/css/all.min.css" rel="stylesheet">

    <!-- ===== GOOGLE FONTS ===== -->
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
            <div class="p-3">
                <p class="text-uppercase fw-bold mb-2 px-2 mt-2"
                   style="color: rgba(212, 175, 55, 0.7); font-size: 0.65rem; letter-spacing: 0.15em;">
                    Menu principal
                </p>
                <a href="<?= $est_enseignant ? 'admin_enseignant_dashboard.php' : 'admin_responsable_dashboard.php' ?>"
                   class="d-flex align-items-center gap-2 px-3 py-2 rounded-3 mb-1 text-decoration-none fw-medium"
                   style="color: rgba(255,255,255,0.65); font-size: 0.875rem;">
                    <i class="fas fa-home" style="width: 20px; text-align: center;"></i> Tableau de bord
                </a>
                <a href="controle_presences.php"
                   class="d-flex align-items-center gap-2 px-3 py-2 rounded-3 mb-1 text-decoration-none fw-medium"
                   style="background: rgba(212, 175, 55, 0.15); color: #D4AF37; border-left: 3px solid #D4AF37; font-size: 0.875rem;">
                    <i class="fas fa-user-check" style="width: 20px; text-align: center;"></i> Contrôle des présences
                </a>
                <a href="admin_messagerie.php"
                   class="d-flex align-items-center gap-2 px-3 py-2 rounded-3 mb-1 text-decoration-none fw-medium"
                   style="color: rgba(255,255,255,0.65); font-size: 0.875rem;">
                    <i class="fas fa-envelope" style="width: 20px; text-align: center;"></i>
                    <span class="flex-grow-1">Messagerie</span>
                    <?php if($non_lus > 0): ?>
                        <span class="badge rounded-pill" style="background: #DC2626; color: white; font-size: 0.65rem;">
                            <?= (int)$non_lus ?>
                        </span>
                    <?php endif; ?>
                </a>
                <?php if($est_enseignant): ?>
                <p class="text-uppercase fw-bold mb-2 px-2 mt-4"
                   style="color: rgba(212, 175, 55, 0.7); font-size: 0.65rem; letter-spacing: 0.15em;">
                    Gestion <?= htmlspecialchars($cycle_libelle) ?>
                </p>
                <a href="mes_eleves.php"
                   class="d-flex align-items-center gap-2 px-3 py-2 rounded-3 mb-1 text-decoration-none fw-medium"
                   style="color: rgba(255,255,255,0.65); font-size: 0.875rem;">
                    <i class="fas fa-users" style="width: 20px; text-align: center;"></i> Mes élèves
                </a>
                <a href="saisie_notes_<?= htmlspecialchars($cycle_enseignant) ?>.php"
                   class="d-flex align-items-center gap-2 px-3 py-2 rounded-3 mb-1 text-decoration-none fw-medium"
                   style="color: rgba(255,255,255,0.65); font-size: 0.875rem;">
                    <i class="fas fa-clipboard-list" style="width: 20px; text-align: center;"></i> Notes
                </a>
                <?php endif; ?>
                <a href="logout.php"
                   class="d-flex align-items-center gap-2 px-3 py-2 rounded-3 mt-4 text-decoration-none fw-medium"
                   style="color: #FCA5A5; font-size: 0.875rem;">
                    <i class="fas fa-sign-out-alt" style="width: 20px; text-align: center;"></i> Déconnexion
                </a>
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
                    <?= strtoupper(substr($_SESSION['prenom'] ?? 'A', 0, 1) . substr($_SESSION['nom'] ?? 'U', 0, 1)) ?>
                </div>
                <div class="flex-grow-1 min-w-0">
                    <p class="mb-0 fw-semibold text-white text-truncate" style="font-size: 0.85rem;">
                        <?= htmlspecialchars(($_SESSION['prenom'] ?? '') . ' ' . ($_SESSION['nom'] ?? 'Utilisateur')) ?>
                    </p>
                    <span class="badge rounded-pill fw-bold text-uppercase"
                          style="background: rgba(212, 175, 55, 0.2); color: #E8C860; font-size: 0.55rem;">
                        <?= $est_enseignant ? 'Enseignant ' . htmlspecialchars($cycle_libelle) : 'Responsable' ?>
                    </span>
                </div>
            </div>
        </div>

        <nav class="flex-grow-1 p-3 overflow-auto">
            <p class="text-uppercase fw-bold mb-2 px-2 mt-2"
               style="color: rgba(212, 175, 55, 0.7); font-size: 0.65rem; letter-spacing: 0.15em;">
                Menu principal
            </p>

            <a href="<?= $est_enseignant ? 'admin_enseignant_dashboard.php' : 'admin_responsable_dashboard.php' ?>"
               class="d-flex align-items-center gap-2 px-3 py-2 rounded-3 mb-1 text-decoration-none fw-medium"
               style="color: rgba(255,255,255,0.65); font-size: 0.875rem;">
                <i class="fas fa-home" style="width: 20px; text-align: center;"></i> Tableau de bord
            </a>

            <a href="controle_presences.php"
               class="d-flex align-items-center gap-2 px-3 py-2 rounded-3 mb-1 text-decoration-none fw-medium"
               style="background: rgba(212, 175, 55, 0.15); color: #D4AF37; border-left: 3px solid #D4AF37; font-size: 0.875rem;">
                <i class="fas fa-user-check" style="width: 20px; text-align: center;"></i> Contrôle des présences
            </a>

            <a href="admin_messagerie.php"
               class="d-flex align-items-center gap-2 px-3 py-2 rounded-3 mb-1 text-decoration-none fw-medium"
               style="color: rgba(255,255,255,0.65); font-size: 0.875rem;">
                <i class="fas fa-envelope" style="width: 20px; text-align: center;"></i>
                <span class="flex-grow-1">Messagerie</span>
                <?php if($non_lus > 0): ?>
                    <span class="badge rounded-pill" style="background: #DC2626; color: white; font-size: 0.65rem;">
                        <?= (int)$non_lus ?>
                    </span>
                <?php endif; ?>
            </a>

            <?php if($est_enseignant): ?>
            <p class="text-uppercase fw-bold mb-2 px-2 mt-4"
               style="color: rgba(212, 175, 55, 0.7); font-size: 0.65rem; letter-spacing: 0.15em;">
                Gestion <?= htmlspecialchars($cycle_libelle) ?>
            </p>

            <a href="mes_eleves.php"
               class="d-flex align-items-center gap-2 px-3 py-2 rounded-3 mb-1 text-decoration-none fw-medium"
               style="color: rgba(255,255,255,0.65); font-size: 0.875rem;">
                <i class="fas fa-users" style="width: 20px; text-align: center;"></i> Mes élèves
            </a>

            <a href="saisie_notes_<?= htmlspecialchars($cycle_enseignant) ?>.php"
               class="d-flex align-items-center gap-2 px-3 py-2 rounded-3 mb-1 text-decoration-none fw-medium"
               style="color: rgba(255,255,255,0.65); font-size: 0.875rem;">
                <i class="fas fa-clipboard-list" style="width: 20px; text-align: center;"></i> Notes
            </a>
            <?php endif; ?>
        </nav>

        <div class="p-3 border-top border-white border-opacity-10">
            <a href="logout.php"
               class="d-flex align-items-center gap-2 px-3 py-2 rounded-3 text-decoration-none fw-medium"
               style="color: #FCA5A5; font-size: 0.875rem;">
                <i class="fas fa-sign-out-alt" style="width: 20px; text-align: center;"></i>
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
                            <i class="fas fa-user-check me-2" style="color: #D4AF37;"></i>
                            Contrôle des présences
                        </h4>
                        <p class="text-secondary small mb-0">
                            <i class="fas fa-calendar-alt me-1" style="color: #D4AF37;"></i>
                            <?php
                            $jours_fr = ['Sunday'=>'Dimanche','Monday'=>'Lundi','Tuesday'=>'Mardi','Wednesday'=>'Mercredi','Thursday'=>'Jeudi','Friday'=>'Vendredi','Saturday'=>'Samedi'];
                            $mois_fr  = ['January'=>'Janvier','February'=>'Février','March'=>'Mars','April'=>'Avril','May'=>'Mai','June'=>'Juin','July'=>'Juillet','August'=>'Août','September'=>'Septembre','October'=>'Octobre','November'=>'Novembre','December'=>'Décembre'];
                            echo $jours_fr[date('l')] . ' ' . date('d') . ' ' . $mois_fr[date('F')] . ' ' . date('Y');
                            ?>
                            <span class="badge rounded-pill ms-2 fw-semibold"
                                  style="background: rgba(10, 37, 64, 0.08); color: #0A2540;">
                                <span class="d-inline-block rounded-circle me-1" style="width:6px; height:6px; background:#10B981;"></span>
                                <?= htmlspecialchars($annee_active['libelle'] ?? 'Aucune année active') ?>
                            </span>
                        </p>
                    </div>
                </div>

                <div class="d-flex align-items-center gap-2 flex-wrap">
                    <a href="logout.php"
                       class="btn btn-sm rounded-pill fw-semibold"
                       style="background: rgba(220, 38, 38, 0.08); color: #DC2626; border: 1px solid rgba(220, 38, 38, 0.15); padding: 8px 18px;">
                        <i class="fas fa-sign-out-alt me-1"></i> Déconnexion
                    </a>
                </div>
            </div>

            <!-- ===== BADGE CYCLE ===== -->
            <div class="mb-4">
                <span class="badge rounded-pill fw-semibold d-inline-flex align-items-center gap-2"
                      style="background: rgba(212, 175, 55, 0.15); color: #B8941F; font-size: 0.85rem; padding: 10px 20px;">
                    <i class="fas <?= htmlspecialchars($cycle_icone) ?>"></i>
                    Cycle <?= htmlspecialchars($cycle_libelle) ?>
                    <span class="text-secondary fw-normal ms-2" style="font-size: 0.8rem;">
                        <i class="fas fa-calendar-week me-1"></i><?= date('d/m/Y', strtotime($date_selected)) ?>
                    </span>
                </span>
            </div>

            <!-- ===== ALERTES ===== -->
            <?php if($message): ?>
            <div class="alert border-0 rounded-4 d-flex align-items-center mb-3"
                 style="background: #DCFCE7; color: #166534; border-left: 4px solid #10B981 !important;">
                <i class="fas fa-check-circle me-2"></i>
                <span class="small fw-medium flex-grow-1">
                    <?= htmlspecialchars($message) ?>
                    <?php if($pdf_genere_url): ?>
                        <a href="<?= htmlspecialchars($pdf_genere_url) ?>" target="_blank" class="ms-2 fw-bold text-decoration-underline" style="color: #166534;">
                            <i class="fas fa-file-pdf me-1"></i> Voir le PDF
                        </a>
                    <?php endif; ?>
                </span>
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

            <!-- ===== FILTRES ===== -->
            <div class="card border-0 rounded-4 shadow-sm mb-4">
                <div class="card-body p-4">
                    <h6 class="fw-bold mb-3" style="color: #0A2540;">
                        <i class="fas fa-filter me-2" style="color: #D4AF37;"></i>
                        Sélection
                    </h6>
                    <form method="GET" class="row g-3 align-items-end">
                        <div class="col-md-3">
                            <label class="form-label fw-semibold small text-uppercase" style="color: #0A2540; letter-spacing: 0.05em;">
                                <i class="fas fa-school me-1"></i> Classe
                            </label>
                            <select name="id_classe" class="form-select rounded-3 border-0 shadow-sm"
                                    style="padding: 10px 14px; background: #F8FAFC;"
                                    onchange="this.form.submit()">
                                <option value="">-- Sélectionner --</option>
                                <?php foreach($classes as $classe): ?>
                                <option value="<?= $classe['id_classe'] ?>" <?= $id_classe_selected == $classe['id_classe'] ? 'selected' : '' ?>>
                                    <?= htmlspecialchars($classe['libelle']) ?>
                                </option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                        <div class="col-md-3">
                            <label class="form-label fw-semibold small text-uppercase" style="color: #0A2540; letter-spacing: 0.05em;">
                                <i class="fas fa-book me-1"></i> Matière
                            </label>
                            <select name="id_matiere" class="form-select rounded-3 border-0 shadow-sm"
                                    style="padding: 10px 14px; background: #F8FAFC;"
                                    onchange="this.form.submit()">
                                <option value="">-- Sélectionner --</option>
                                <?php foreach($matieres as $matiere): ?>
                                <option value="<?= $matiere['id_matiere'] ?>" <?= $id_matiere_selected == $matiere['id_matiere'] ? 'selected' : '' ?>>
                                    <?= htmlspecialchars($matiere['libelle']) ?>
                                </option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                        <div class="col-md-3">
                            <label class="form-label fw-semibold small text-uppercase" style="color: #0A2540; letter-spacing: 0.05em;">
                                <i class="fas fa-calendar-day me-1"></i> Date
                            </label>
                            <input type="date" name="date" class="form-control rounded-3 border-0 shadow-sm"
                                   style="padding: 10px 14px; background: #F8FAFC;"
                                   value="<?= $date_selected ?>" onchange="this.form.submit()">
                        </div>
                        <div class="col-md-3">
                            <a href="controle_presences.php" class="btn w-100 rounded-3 fw-semibold"
                               style="background: rgba(10, 37, 64, 0.08); color: #0A2540; border: none; padding: 10px 14px;">
                                <i class="fas fa-undo me-1"></i> Réinitialiser
                            </a>
                        </div>
                    </form>
                </div>
            </div>

            <!-- ===== STATISTIQUES ===== -->
            <?php if($id_classe_selected > 0 && $id_matiere_selected > 0 && !empty($eleves_liste)): ?>
            <div class="row g-3 mb-4">
                <div class="col-6 col-md-3 col-lg">
                    <div class="card border-0 rounded-4 shadow-sm p-3 h-100 text-center">
                        <div class="d-flex justify-content-center mb-2">
                            <div class="d-flex align-items-center justify-content-center rounded-3"
                                 style="width: 48px; height: 48px; background: rgba(16, 185, 129, 0.12); color: #059669; font-size: 1.3rem;">
                                <i class="fas fa-check-circle"></i>
                            </div>
                        </div>
                        <div class="fw-black" style="font-size: 1.85rem; color: #059669; letter-spacing: -0.5px;">
                            <?= $stats_presences['present'] ?>
                        </div>
                        <div class="small text-secondary fw-semibold">Présents</div>
                    </div>
                </div>
                <div class="col-6 col-md-3 col-lg">
                    <div class="card border-0 rounded-4 shadow-sm p-3 h-100 text-center">
                        <div class="d-flex justify-content-center mb-2">
                            <div class="d-flex align-items-center justify-content-center rounded-3"
                                 style="width: 48px; height: 48px; background: rgba(220, 38, 38, 0.12); color: #DC2626; font-size: 1.3rem;">
                                <i class="fas fa-times-circle"></i>
                            </div>
                        </div>
                        <div class="fw-black" style="font-size: 1.85rem; color: #DC2626; letter-spacing: -0.5px;">
                            <?= $stats_presences['absent'] ?>
                        </div>
                        <div class="small text-secondary fw-semibold">Absents</div>
                    </div>
                </div>
                <div class="col-6 col-md-3 col-lg">
                    <div class="card border-0 rounded-4 shadow-sm p-3 h-100 text-center">
                        <div class="d-flex justify-content-center mb-2">
                            <div class="d-flex align-items-center justify-content-center rounded-3"
                                 style="width: 48px; height: 48px; background: rgba(245, 158, 11, 0.12); color: #D97706; font-size: 1.3rem;">
                                <i class="fas fa-clock"></i>
                            </div>
                        </div>
                        <div class="fw-black" style="font-size: 1.85rem; color: #D97706; letter-spacing: -0.5px;">
                            <?= $stats_presences['retard'] ?>
                        </div>
                        <div class="small text-secondary fw-semibold">Retards</div>
                    </div>
                </div>
                <div class="col-6 col-md-3 col-lg">
                    <div class="card border-0 rounded-4 shadow-sm p-3 h-100 text-center">
                        <div class="d-flex justify-content-center mb-2">
                            <div class="d-flex align-items-center justify-content-center rounded-3"
                                 style="width: 48px; height: 48px; background: rgba(59, 130, 246, 0.12); color: #2563EB; font-size: 1.3rem;">
                                <i class="fas fa-file-alt"></i>
                            </div>
                        </div>
                        <div class="fw-black" style="font-size: 1.85rem; color: #2563EB; letter-spacing: -0.5px;">
                            <?= $stats_presences['absent_justifie'] ?>
                        </div>
                        <div class="small text-secondary fw-semibold">Justifiés</div>
                    </div>
                </div>
                <div class="col-6 col-md-3 col-lg">
                    <div class="card border-0 rounded-4 shadow-sm p-3 h-100 text-center">
                        <div class="d-flex justify-content-center mb-2">
                            <div class="d-flex align-items-center justify-content-center rounded-3"
                                 style="width: 48px; height: 48px; background: rgba(212, 175, 55, 0.15); color: #B8941F; font-size: 1.3rem;">
                                <i class="fas fa-users"></i>
                            </div>
                        </div>
                        <div class="fw-black" style="font-size: 1.85rem; color: #0A2540; letter-spacing: -0.5px;">
                            <?= $total_eleves ?>
                        </div>
                        <div class="small text-secondary fw-semibold">Total élèves</div>
                    </div>
                </div>
            </div>
            <?php endif; ?>

            <!-- ===== TABLEAU DE PRÉSENCES ===== -->
            <div class="card border-0 rounded-4 shadow-sm mb-4">
                <div class="card-body p-4">
                    <?php if($id_classe_selected > 0 && $id_matiere_selected > 0): ?>
                        <?php if(!empty($eleves_liste)): ?>
                        <form method="POST" id="presenceForm">
                            <input type="hidden" name="action" value="enregistrer_presences">
                            <input type="hidden" name="id_classe" value="<?= $id_classe_selected ?>">
                            <input type="hidden" name="id_matiere" value="<?= $id_matiere_selected ?>">
                            <input type="hidden" name="date_jour" value="<?= $date_selected ?>">
                            
                            <div class="d-flex justify-content-between align-items-center mb-3 flex-wrap gap-2">
                                <div>
                                    <span class="fw-semibold" style="color: #0A2540;">
                                        <i class="fas fa-users me-1" style="color: #D4AF37;"></i>
                                        <?= count($eleves_liste) ?> élève(s)
                                    </span>
                                    <span class="text-secondary ms-2">·</span>
                                    <span class="text-secondary small">
                                        <i class="fas fa-calendar-day me-1"></i>
                                        <?= date('d/m/Y', strtotime($date_selected)) ?>
                                    </span>
                                </div>
                                <div class="d-flex gap-2 flex-wrap">
                                    <button type="button" class="btn btn-sm rounded-pill fw-semibold"
                                            style="background: #DCFCE7; color: #166534; border: none; padding: 6px 14px;"
                                            onclick="setAllStatus('PRESENT')">
                                        <i class="fas fa-check me-1"></i> Tous présents
                                    </button>
                                    <button type="button" class="btn btn-sm rounded-pill fw-semibold"
                                            style="background: #FEE2E2; color: #991B1B; border: none; padding: 6px 14px;"
                                            onclick="setAllStatus('ABSENT')">
                                        <i class="fas fa-times me-1"></i> Tous absents
                                    </button>
                                    <button type="button" class="btn btn-sm rounded-pill fw-semibold"
                                            style="background: #FEF3C7; color: #92400E; border: none; padding: 6px 14px;"
                                            onclick="setAllStatus('RETARD')">
                                        <i class="fas fa-clock me-1"></i> Tous en retard
                                    </button>
                                </div>
                            </div>
                            
                            <div class="table-responsive">
                                <table class="table table-hover align-middle mb-0">
                                    <thead>
                                        <tr>
                                            <th class="text-uppercase small fw-bold text-secondary" style="font-size: 0.7rem; width:50px;">N°</th>
                                            <th class="text-uppercase small fw-bold text-secondary" style="font-size: 0.7rem;">Matricule</th>
                                            <th class="text-uppercase small fw-bold text-secondary" style="font-size: 0.7rem;">Élève</th>
                                            <th class="text-uppercase small fw-bold text-secondary" style="font-size: 0.7rem; min-width:180px;">Statut</th>
                                            <th class="text-uppercase small fw-bold text-secondary" style="font-size: 0.7rem; min-width:200px;">Motif</th>
                                        </tr>
                                    </thead>
                                    <tbody>
                                        <?php $i = 1; foreach($eleves_liste as $eleve): 
                                            $statut_actuel = isset($presences_existantes[$eleve['id_eleve']]) ? $presences_existantes[$eleve['id_eleve']]['statut'] : 'PRESENT';
                                            $motif_actuel = isset($presences_existantes[$eleve['id_eleve']]) ? $presences_existantes[$eleve['id_eleve']]['motif'] : '';
                                        ?>
                                        <tr>
                                            <td class="text-secondary small"><?= $i++ ?></td>
                                            <td>
                                                <code style="color: #B8941F; background: rgba(212, 175, 55, 0.1); padding: 2px 8px; border-radius: 6px;">
                                                    <?= htmlspecialchars($eleve['matricule']) ?>
                                                </code>
                                            </td>
                                            <td>
                                                <strong style="color: #0A2540;"><?= htmlspecialchars($eleve['prenom'] . ' ' . $eleve['nom']) ?></strong>
                                            </td>
                                            <td>
                                                <select name="presence_<?= $eleve['id_eleve'] ?>" 
                                                        class="form-select form-select-sm rounded-3 border-0 shadow-sm presence-select" 
                                                        data-eleve="<?= $eleve['id_eleve'] ?>" 
                                                        style="min-width:160px; background: #F8FAFC; padding: 8px 12px;">
                                                    <option value="PRESENT" <?= $statut_actuel == 'PRESENT' ? 'selected' : '' ?>>Présent</option>
                                                    <option value="ABSENT" <?= $statut_actuel == 'ABSENT' ? 'selected' : '' ?>>Absent</option>
                                                    <option value="RETARD" <?= $statut_actuel == 'RETARD' ? 'selected' : '' ?>>Retard</option>
                                                    <option value="ABSENT_JUSTIFIE" <?= $statut_actuel == 'ABSENT_JUSTIFIE' ? 'selected' : '' ?>>Absent justifié</option>
                                                </select>
                                            </td>
                                            <td>
                                                <input type="text" name="motif_<?= $eleve['id_eleve'] ?>" 
                                                       class="form-control form-control-sm rounded-3 border-0 shadow-sm motif-input" 
                                                       style="background: #F8FAFC; padding: 8px 12px;"
                                                       placeholder="Motif (optionnel)" 
                                                       value="<?= htmlspecialchars($motif_actuel) ?>" 
                                                       <?= $statut_actuel == 'PRESENT' ? 'style="display:none; background: #F8FAFC; padding: 8px 12px;"' : '' ?>>
                                            </td>
                                        </tr>
                                        <?php endforeach; ?>
                                    </tbody>
                                </table>
                            </div>
                            
                            <div class="mt-4 d-flex gap-2 flex-wrap">
                                <button type="submit" class="btn rounded-pill fw-semibold px-4"
                                        style="background: linear-gradient(135deg, #D4AF37 0%, #B8941F 100%); color: white; border: none; padding: 12px 24px;">
                                    <i class="fas fa-save me-1"></i> Enregistrer les présences
                                </button>
                                
                                <?php if($est_enseignant): ?>
                                <button type="button" class="btn rounded-pill fw-semibold px-4"
                                        data-bs-toggle="modal" data-bs-target="#rapportModal"
                                        style="background: #DCFCE7; color: #166534; border: none; padding: 12px 24px;">
                                    <i class="fas fa-file-pdf me-1"></i> Envoyer rapport PDF
                                </button>
                                <?php endif; ?>
                                
                                <button type="reset" class="btn rounded-pill fw-semibold px-4"
                                        style="background: rgba(10, 37, 64, 0.08); color: #0A2540; border: none; padding: 12px 24px;">
                                    <i class="fas fa-undo me-1"></i> Réinitialiser
                                </button>
                            </div>
                        </form>
                        <?php else: ?>
                        <div class="text-center py-5">
                            <i class="fas fa-users" style="font-size: 3rem; color: #CBD5E1;"></i>
                            <h6 class="mt-3 fw-bold" style="color: #0A2540;">Aucun élève inscrit dans cette classe</h6>
                            <p class="text-secondary small mb-0">Veuillez vérifier les inscriptions de la classe.</p>
                        </div>
                        <?php endif; ?>
                    <?php else: ?>
                    <div class="text-center py-5">
                        <i class="fas fa-user-check" style="font-size: 3rem; color: #CBD5E1;"></i>
                        <h6 class="mt-3 fw-bold" style="color: #0A2540;">Sélectionnez une classe et une matière</h6>
                        <p class="text-secondary small mb-0">Utilisez les filtres ci-dessus pour commencer le contrôle des présences.</p>
                    </div>
                    <?php endif; ?>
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
<!-- ===== MODAL RAPPORT PDF ===== -->
<!-- ============================================================ -->
<div class="modal fade" id="rapportModal" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered">
        <div class="modal-content border-0 rounded-4 shadow">
            <div class="modal-header border-bottom" style="border-color: #E2E8F0 !important;">
                <h5 class="modal-title fw-bold" style="color: #0A2540; font-family: 'Playfair Display', serif;">
                    <i class="fas fa-file-pdf me-2" style="color: #DC2626;"></i>
                    Envoyer un rapport PDF
                </h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
            </div>
            <form method="POST">
                <div class="modal-body">
                    <input type="hidden" name="action" value="envoyer_rapport">
                    <input type="hidden" name="id_classe" value="<?= $id_classe_selected ?>">
                    <input type="hidden" name="id_matiere" value="<?= $id_matiere_selected ?>">
                    
                    <div class="mb-3">
                        <label class="form-label fw-semibold small text-uppercase" style="color: #0A2540; letter-spacing: 0.05em;">
                            <i class="fas fa-calendar-alt me-1"></i> Date du rapport
                        </label>
                        <input type="date" name="date_rapport" class="form-control rounded-3 border-0 shadow-sm"
                               style="padding: 10px 14px; background: #F8FAFC;"
                               value="<?= $date_selected ?>" required>
                        <small class="text-secondary d-block mt-1">Le rapport couvrira uniquement cette journée.</small>
                    </div>
                    
                    <div class="alert border-0 rounded-3 d-flex align-items-center mb-0"
                         style="background: #DBEAFE; color: #1E40AF;">
                        <i class="fas fa-info-circle me-2"></i>
                        <span class="small">
                            Le rapport sera envoyé au Responsable Pédagogique du cycle <strong><?= htmlspecialchars($cycle_libelle) ?></strong>.
                        </span>
                    </div>
                </div>
                <div class="modal-footer border-top" style="border-color: #E2E8F0 !important;">
                    <button type="button" class="btn rounded-pill fw-semibold"
                            data-bs-dismiss="modal"
                            style="background: rgba(10, 37, 64, 0.08); color: #0A2540; border: none; padding: 10px 20px;">
                        <i class="fas fa-times me-1"></i> Annuler
                    </button>
                    <button type="submit" class="btn rounded-pill fw-semibold"
                            style="background: linear-gradient(135deg, #D4AF37 0%, #B8941F 100%); color: white; border: none; padding: 10px 24px;">
                        <i class="fas fa-file-pdf me-1"></i> Générer et envoyer
                    </button>
                </div>
            </form>
        </div>
    </div>
</div>

<!-- ===== BOOTSTRAP JS ===== -->
<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/js/bootstrap.bundle.min.js"></script>

<script>
    document.querySelectorAll('.presence-select').forEach(select => {
        select.addEventListener('change', function() {
            const eleveId = this.dataset.eleve;
            const motifInput = document.querySelector(`input[name="motif_${eleveId}"]`);
            if (this.value === 'PRESENT') {
                motifInput.style.display = 'none';
                motifInput.value = '';
            } else {
                motifInput.style.display = 'block';
            }
        });
        
        const event = new Event('change');
        select.dispatchEvent(event);
    });
    
    function setAllStatus(status) {
        document.querySelectorAll('.presence-select').forEach(select => {
            select.value = status;
            select.dispatchEvent(new Event('change'));
        });
    }
    
    document.getElementById('presenceForm')?.addEventListener('submit', function(e) {
        if (!confirm('Confirmez-vous l\'enregistrement de ces présences ?')) {
            e.preventDefault();
        }
    });
    
    document.addEventListener('keydown', function(e) {
        if ((e.ctrlKey || e.metaKey) && e.key === 's') {
            e.preventDefault();
            const form = document.getElementById('presenceForm');
            if (form && confirm('Confirmez-vous l\'enregistrement de ces présences ?')) {
                form.submit();
            }
        }
    });
</script>

</body>
</html>