<?php
// admin_directeur_etudes.php - Tableau de bord Directeur des Études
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

function estNiveauMatiereParEnseignant($libelle) {
    $type = determinerTypeNiveau($libelle);
    return $type === 'college' || $type === 'lycee';
}

function estNiveauCollege($libelle) {
    return estNiveauMatiereParEnseignant($libelle);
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

// ===== VÉRIFIER L'EXISTENCE DE LA TABLE COMPETENCES =====
try {
    $stmt = $pdo->query("SHOW TABLES LIKE 'competences'");
    if (!$stmt->fetch()) {
        $pdo->exec("
            CREATE TABLE competences (
                id_competence INT(11) NOT NULL AUTO_INCREMENT,
                id_niveau INT(11) NOT NULL,
                libelle VARCHAR(150) NOT NULL,
                PRIMARY KEY (id_competence),
                KEY fk_competence_niveau (id_niveau),
                CONSTRAINT fk_competence_niveau FOREIGN KEY (id_niveau) REFERENCES niveaux(id_niveau) ON DELETE CASCADE
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
        ");
    }
} catch (PDOException $e) {}

// ===== VÉRIFIER L'EXISTENCE DE LA TABLE COMPETENCES_ENSEIGNANTS =====
try {
    $stmt = $pdo->query("SHOW TABLES LIKE 'competences_enseignants'");
    if (!$stmt->fetch()) {
        $pdo->exec("
            CREATE TABLE competences_enseignants (
                id_competence_enseignant INT(11) NOT NULL AUTO_INCREMENT,
                id_competence INT(11) NOT NULL,
                id_enseignant INT(11) NOT NULL,
                id_classe INT(11) NOT NULL,
                date_attribution DATETIME DEFAULT CURRENT_TIMESTAMP,
                PRIMARY KEY (id_competence_enseignant),
                UNIQUE KEY unique_competence_enseignant_classe (id_competence, id_enseignant, id_classe),
                KEY fk_ce_competence (id_competence),
                KEY fk_ce_enseignant (id_enseignant),
                KEY fk_ce_classe (id_classe),
                CONSTRAINT fk_ce_competence FOREIGN KEY (id_competence) REFERENCES competences(id_competence) ON DELETE CASCADE,
                CONSTRAINT fk_ce_enseignant FOREIGN KEY (id_enseignant) REFERENCES enseignants(id_enseignant) ON DELETE CASCADE,
                CONSTRAINT fk_ce_classe FOREIGN KEY (id_classe) REFERENCES classes(id_classe) ON DELETE CASCADE
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
        ");
    }
} catch (PDOException $e) {}

// ===== FONCTIONS DE GESTION DES ENSEIGNANTS PAR NIVEAU =====
function getEnseignantsGroupesParNiveau($pdo, $actif_uniquement = true) {
    try {
        $sql = "SELECT e.*, n.libelle as niveau_libelle, n.id_niveau FROM enseignants e LEFT JOIN niveaux n ON e.id_niveau = n.id_niveau";
        if($actif_uniquement) { $sql .= " AND e.actif = 1"; }
        $sql .= " ORDER BY n.libelle, e.nom ASC, e.prenom ASC";
        $stmt = $pdo->query($sql);
        $enseignants = $stmt->fetchAll();
        $groupes = [];
        foreach($enseignants as $enseignant) {
            $libelle = $enseignant['niveau_libelle'] ?? 'Niveau non défini';
            if(!isset($groupes[$libelle])) { $groupes[$libelle] = []; }
            $groupes[$libelle][] = $enseignant;
        }
        return $groupes;
    } catch(PDOException $e) { return []; }
}

function getEnseignantsAvecClassesParNiveau($pdo, $actif_uniquement = true) {
    try {
        $sql = "SELECT e.*, n.libelle as niveau_libelle,
                c.id_classe, c.libelle AS classe_libelle,
                m.id_matiere, m.libelle AS matiere_libelle, m.coefficient
            FROM enseignants e
            LEFT JOIN niveaux n ON e.id_niveau = n.id_niveau
            LEFT JOIN matieres_classes mc ON mc.id_enseignant = e.id_enseignant
            LEFT JOIN classes c ON mc.id_classe = c.id_classe
            LEFT JOIN matieres m ON mc.id_matiere = m.id_matiere AND m.id_niveau = c.id_niveau";
        if($actif_uniquement) { $sql .= " WHERE e.actif = 1"; }
        $sql .= " ORDER BY n.libelle, e.nom ASC, e.prenom ASC, c.libelle, m.libelle";
        $stmt = $pdo->query($sql);
        $lignes = $stmt->fetchAll();
        $groupes = [];
        foreach($lignes as $ligne) {
            $libelle = $ligne['niveau_libelle'] ?? 'Niveau non défini';
            $id_enseignant = (int)$ligne['id_enseignant'];
            if(!isset($groupes[$libelle][$id_enseignant])) {
                $enseignant = $ligne;
                $enseignant['affectations'] = [];
                unset($enseignant['id_classe'], $enseignant['classe_libelle'], $enseignant['id_matiere'], $enseignant['matiere_libelle'], $enseignant['coefficient']);
                $groupes[$libelle][$id_enseignant] = $enseignant;
            }
            if(!empty($ligne['id_classe']) && !empty($ligne['id_matiere'])) {
                $groupes[$libelle][$id_enseignant]['affectations'][] = [
                    'classe' => $ligne['classe_libelle'],
                    'matiere' => $ligne['matiere_libelle'],
                    'coefficient' => $ligne['coefficient']
                ];
            }
        }
        foreach($groupes as $libelle => $enseignants) {
            $groupes[$libelle] = array_values($enseignants);
        }
        return $groupes;
    } catch(PDOException $e) { return []; }
}

function getStatistiquesEnseignantsParNiveau($pdo, $actif_uniquement = true) {
    try {
        $sql = "SELECT n.libelle as niveau_libelle, COUNT(e.id_enseignant) as total FROM niveaux n LEFT JOIN enseignants e ON e.id_niveau = n.id_niveau";
        if($actif_uniquement) { $sql .= " AND e.actif = 1"; }
        $sql .= " GROUP BY n.id_niveau, n.libelle ORDER BY n.libelle";
        $stmt = $pdo->query($sql);
        $resultats = $stmt->fetchAll();
        $stats = [];
        foreach($resultats as $row) { $stats[$row['niveau_libelle']] = (int)$row['total']; }
        return $stats;
    } catch(PDOException $e) { return []; }
}

// ===== DÉTERMINER LE TYPE D'UTILISATEUR =====
$type_utilisateur = $_SESSION['type_utilisateur'] ?? '';
$role_nom = $_SESSION['role_nom'] ?? '';
$user_id = $_SESSION['user_id'];

$acces_autorise = false;
$roles_autorises = ['DIRECTEUR_ETUDES', 'PROMOTEUR', 'DG', 'DGA', 'DAF'];

if($type_utilisateur == 'utilisateur') {
    $stmt = $pdo->prepare("SELECT r.nom_role FROM utilisateurs u JOIN roles r ON u.id_role = r.id_role WHERE u.id_utilisateur = ?");
    $stmt->execute([$user_id]);
    $role = $stmt->fetch();
    if($role && in_array($role['nom_role'], $roles_autorises)) {
        $acces_autorise = true; $role_nom = $role['nom_role']; $_SESSION['role_nom'] = $role_nom;
    }
} elseif($type_utilisateur == 'personnel') {
    $stmt = $pdo->prepare("SELECT r.nom_role FROM personnel_administratif p LEFT JOIN roles r ON p.id_role = r.id_role WHERE p.id_personnel = ? AND p.actif = 1");
    $stmt->execute([$user_id]);
    $role = $stmt->fetch();
    if($role && in_array($role['nom_role'], $roles_autorises)) {
        $acces_autorise = true; $role_nom = $role['nom_role']; $_SESSION['role_nom'] = $role_nom;
    }
}

if(!$acces_autorise) { header('Location: acces_refuse.php'); exit; }

// Récupérer les infos de l'utilisateur
if($type_utilisateur == 'utilisateur') {
    $stmt = $pdo->prepare("SELECT * FROM utilisateurs WHERE id_utilisateur = ?");
    $stmt->execute([$user_id]);
    $user = $stmt->fetch();
} else {
    $stmt = $pdo->prepare("SELECT * FROM personnel_administratif WHERE id_personnel = ?");
    $stmt->execute([$user_id]);
    $user = $stmt->fetch();
}

// Récupérer l'ID de la matière "Toutes matières"
$stmt = $pdo->prepare("SELECT id_matiere FROM matieres WHERE libelle = 'Toutes matières' LIMIT 1");
$stmt->execute();
$matiere_general = $stmt->fetch();
$id_matiere_general = $matiere_general ? $matiere_general['id_matiere'] : null;

if(!$id_matiere_general) {
    $stmt = $pdo->prepare("INSERT INTO matieres (libelle, coefficient) VALUES ('Toutes matières', 1)");
    $stmt->execute();
    $id_matiere_general = $pdo->lastInsertId();
}

// ===== TRAITEMENT DES FORMULAIRES =====
$message = '';
$erreur = '';

if($_SERVER['REQUEST_METHOD'] == 'POST' && isset($_POST['action'])) {
    if($_POST['action'] == 'attribuer_enseignant') {
        $id_classe = (int)($_POST['id_classe'] ?? 0);
        $id_enseignant = (int)($_POST['id_enseignant'] ?? 0);
        $est_selection_competences = isset($_POST['id_competence']);
        $champ_selection = $est_selection_competences ? 'id_competence' : 'id_matiere';
        $selection_brute = $_POST[$champ_selection] ?? [];
        $ids_selectionnes = [];

        if(!is_array($selection_brute)) {
            $erreur = 'Veuillez sélectionner une ou plusieurs matières ou compétences.';
        } else {
            foreach($selection_brute as $id_selectionne) {
                $id_valide = is_scalar($id_selectionne) ? filter_var($id_selectionne, FILTER_VALIDATE_INT) : false;
                if($id_valide === false || (int)$id_valide <= 0) {
                    $erreur = 'Veuillez sélectionner une ou plusieurs matières ou compétences valides.';
                    break;
                }
                $ids_selectionnes[] = (int)$id_valide;
            }
            $ids_selectionnes = array_values(array_unique($ids_selectionnes));
        }

        if($erreur === '' && ($id_classe <= 0 || $id_enseignant <= 0 || empty($ids_selectionnes))) {
            $erreur = 'Veuillez remplir tous les champs obligatoires.';
        } elseif($erreur === '') {
            $stmt = $pdo->prepare("SELECT c.id_niveau, n.libelle AS niveau_libelle FROM classes c LEFT JOIN niveaux n ON c.id_niveau = n.id_niveau WHERE c.id_classe = ? LIMIT 1");
            $stmt->execute([$id_classe]);
            $classe_info = $stmt->fetch();

            $stmt = $pdo->prepare("SELECT id_niveau, actif FROM enseignants WHERE id_enseignant = ? LIMIT 1");
            $stmt->execute([$id_enseignant]);
            $enseignant_info = $stmt->fetch();

            if(!$classe_info) {
                $erreur = 'La classe sélectionnée est introuvable.';
            } elseif(!$enseignant_info || (int)$enseignant_info['actif'] !== 1) {
                $erreur = 'L\'enseignant sélectionné est introuvable ou inactif.';
            } else {
                $niveau_classe = $classe_info['id_niveau'];
                $libelle_classe = $classe_info['niveau_libelle'] ?? '';
                $enseignant_niveau = $enseignant_info['id_niveau'];
                $type_niveau = determinerTypeNiveau($libelle_classe);
                $est_creche_prescolaire = ($type_niveau === 'creche' || $type_niveau === 'prescolaire');

                if($niveau_classe && $enseignant_niveau && (int)$niveau_classe !== (int)$enseignant_niveau) {
                    $erreur = 'Cet enseignant n\'appartient pas au même niveau que la classe sélectionnée.';
                } else {
                    if($est_creche_prescolaire !== $est_selection_competences) {
                        $erreur = $est_creche_prescolaire
                            ? 'Veuillez sélectionner une ou plusieurs compétences pour cet enseignant.'
                            : 'Veuillez sélectionner une ou plusieurs matières pour cet enseignant.';
                    } elseif($est_creche_prescolaire) {
                        $placeholders = implode(',', array_fill(0, count($ids_selectionnes), '?'));
                        $stmt = $pdo->prepare("SELECT id_competence FROM competences WHERE id_niveau = ? AND id_competence IN ($placeholders)");
                        $stmt->execute(array_merge([(int)$niveau_classe], $ids_selectionnes));
                        $competences_valides = array_map('intval', $stmt->fetchAll(PDO::FETCH_COLUMN));

                        if(count($competences_valides) !== count($ids_selectionnes)) {
                            $erreur = 'Une ou plusieurs compétences sélectionnées ne correspondent pas au niveau de la classe.';
                        } else {
                            $stmt = $pdo->prepare("SELECT COUNT(*) AS total FROM competences_enseignants WHERE id_classe = ? AND id_competence IN ($placeholders)");
                            $stmt->execute(array_merge([$id_classe], $ids_selectionnes));
                            if((int)$stmt->fetch()['total'] > 0) {
                                $erreur = 'Au moins une compétence sélectionnée est déjà attribuée à un enseignant pour cette classe.';
                            } else {
                                $pdo->beginTransaction();
                                $stmt = $pdo->prepare("INSERT INTO competences_enseignants (id_competence, id_enseignant, id_classe) VALUES (?, ?, ?)");
                                foreach($ids_selectionnes as $id_competence) {
                                    $stmt->execute([$id_competence, $id_enseignant, $id_classe]);
                                }
                                $pdo->commit();
                                $message = count($ids_selectionnes) . ' compétence(s) attribuée(s) avec succès à l\'enseignant.';
                            }
                        }
                    } else {
                        $placeholders = implode(',', array_fill(0, count($ids_selectionnes), '?'));
                        $stmt = $pdo->prepare("SELECT id_matiere FROM matieres WHERE id_niveau = ? AND libelle != 'Toutes matières' AND id_matiere IN ($placeholders)");
                        $stmt->execute(array_merge([(int)$niveau_classe], $ids_selectionnes));
                        $matieres_valides = array_map('intval', $stmt->fetchAll(PDO::FETCH_COLUMN));

                        if(count($matieres_valides) !== count($ids_selectionnes) || in_array((int)$id_matiere_general, $ids_selectionnes, true)) {
                            $erreur = 'Une ou plusieurs matières sélectionnées ne sont pas valides.';
                        } else {
                            $stmt = $pdo->prepare("SELECT COUNT(*) AS total FROM matieres_classes WHERE id_classe = ? AND id_matiere IN ($placeholders)");
                            $stmt->execute(array_merge([$id_classe], $ids_selectionnes));
                            if((int)$stmt->fetch()['total'] > 0) {
                                $erreur = 'Au moins une matière sélectionnée possède déjà un enseignant dans cette classe.';
                            } else {
                                $pdo->beginTransaction();
                                $stmt = $pdo->prepare("INSERT INTO matieres_classes (id_matiere, id_classe, id_enseignant) VALUES (?, ?, ?)");
                                foreach($ids_selectionnes as $id_matiere) {
                                    $stmt->execute([$id_matiere, $id_classe, $id_enseignant]);
                                }
                                $pdo->commit();
                                $message = count($ids_selectionnes) . ' matière(s) attribuée(s) avec succès à l\'enseignant.';
                            }
                        }
                    }
                }
            }
        }
    }

    if($_POST['action'] == 'supprimer_attribution') {
        $id_matiere = (int)$_POST['id_matiere'];
        $id_classe = (int)$_POST['id_classe'];
        $stmt = $pdo->prepare("DELETE FROM matieres_classes WHERE id_matiere = ? AND id_classe = ?");
        $stmt->execute([$id_matiere, $id_classe]);
        $message = 'Attribution supprimée avec succès.';
    }

    if($_POST['action'] == 'supprimer_attribution_competence') {
        $id_competence_enseignant = (int)($_POST['id_competence_enseignant'] ?? 0);
        if($id_competence_enseignant > 0) {
            $stmt = $pdo->prepare("DELETE FROM competences_enseignants WHERE id_competence_enseignant = ?");
            $stmt->execute([$id_competence_enseignant]);
            $message = 'Attribution de compétence supprimée avec succès.';
        }
    }
}

// ===== RÉCUPÉRATION DES DONNÉES =====
$stmt = $pdo->query("SELECT * FROM niveaux ORDER BY id_niveau");
$niveaux = $stmt->fetchAll();

$stmt = $pdo->query("SELECT c.*, n.libelle as niveau, n.id_niveau FROM classes c LEFT JOIN niveaux n ON c.id_niveau = n.id_niveau ORDER BY n.id_niveau, c.libelle");
$classes = $stmt->fetchAll();

$stmt = $pdo->query("SELECT e.*, n.libelle as niveau, n.id_niveau FROM enseignants e LEFT JOIN niveaux n ON e.id_niveau = n.id_niveau WHERE e.actif = 1 ORDER BY n.id_niveau, e.nom ASC");
$enseignants = $stmt->fetchAll();

$stmt = $pdo->query("SELECT * FROM matieres WHERE libelle != 'Toutes matières' ORDER BY libelle ASC");
$matieres = $stmt->fetchAll();
$matieres_par_niveau = [];
foreach($matieres as $matiere) {
    if(!empty($matiere['id_niveau'])) {
        $id_niveau_matiere = (int)$matiere['id_niveau'];
        $matieres_par_niveau[$id_niveau_matiere][] = $matiere;
    }
}

$stmt = $pdo->query("SELECT mc.*, c.libelle as classe, c.id_niveau, n.libelle as niveau_libelle, m.libelle as matiere, e.nom as enseignant_nom, e.prenom as enseignant_prenom FROM matieres_classes mc JOIN classes c ON mc.id_classe = c.id_classe LEFT JOIN niveaux n ON c.id_niveau = n.id_niveau JOIN matieres m ON mc.id_matiere = m.id_matiere AND m.id_niveau = c.id_niveau AND m.libelle != 'Toutes matières' JOIN enseignants e ON mc.id_enseignant = e.id_enseignant ORDER BY n.id_niveau, c.libelle");
$attributions = $stmt->fetchAll();

$attributions_par_niveau = [];
foreach($attributions as $attr) {
    $cle_niveau = $attr['niveau_libelle'] ?: 'Niveau non défini';
    if(!isset($attributions_par_niveau[$cle_niveau])) { $attributions_par_niveau[$cle_niveau] = []; }
    $attributions_par_niveau[$cle_niveau][] = $attr;
}

$enseignants_groupes = getEnseignantsGroupesParNiveau($pdo, true);
$enseignants_avec_classes = getEnseignantsAvecClassesParNiveau($pdo, true);
$stats_enseignants_par_niveau = getStatistiquesEnseignantsParNiveau($pdo, true);

// ===== STATISTIQUES =====
$stats = [];
$stats['total_classes'] = count($classes);
$stats['total_enseignants'] = count($enseignants);
$stats['total_matieres'] = count($matieres);
$stats['total_attributions'] = count($attributions);

$stmt = $pdo->query("SELECT COUNT(*) as total FROM eleves WHERE statut = 'ACTIF'");
$stats['total_eleves'] = $stmt->fetch()['total'] ?? 0;

$stmt = $pdo->query("SELECT ROUND(AVG(note), 2) as moyenne FROM notes");
$stats['moyenne_generale'] = $stmt->fetch()['moyenne'] ?? 0;

$stmt = $pdo->query("SELECT COUNT(*) as total FROM notes");
$stats['total_notes'] = $stmt->fetch()['total'] ?? 0;

$stmt = $pdo->query("SELECT * FROM annees_scolaires WHERE active = 1");
$annee_active = $stmt->fetch();

$stmt = $pdo->prepare("SELECT COUNT(*) as total FROM messages WHERE id_destinataire = ? AND lu = 0");
$stmt->execute([$_SESSION['user_id']]);
$non_lus = $stmt->fetch()['total'] ?? 0;

try {
    $stmt = $pdo->query("SHOW TABLES LIKE 'competences'");
    if ($stmt->fetch()) {
        $stmt = $pdo->query("SELECT COUNT(*) as total FROM competences");
        $stats['total_competences'] = $stmt->fetch()['total'] ?? 0;
    } else { $stats['total_competences'] = 0; }
} catch (PDOException $e) { $stats['total_competences'] = 0; }

$total_competences = $stats['total_competences'] ?? 0;

// Notifications de validation des bulletins
try {
    $stmt = $pdo->query("SHOW TABLES LIKE 'notifications_validation_bulletin'");
    if ($stmt->fetch()) {
        $stmt = $pdo->query("SELECT COUNT(*) as total FROM notifications_validation_bulletin WHERE lu_par_directeur_etudes = 0");
        $stats['notifications_validation_non_lues'] = $stmt->fetch()['total'] ?? 0;
    } else { $stats['notifications_validation_non_lues'] = 0; }
} catch (PDOException $e) { $stats['notifications_validation_non_lues'] = 0; }

// ===== DERNIÈRES NOTES : récupération dynamique du barème (note_sur) =====
$stmt = $pdo->query("
    SELECT n.id_note, n.note,
           ev.note_sur,
           ev.libelle AS evaluation_libelle,
           e.nom, e.prenom, e.matricule,
           m.libelle AS matiere
    FROM notes n
    JOIN eleves e ON n.id_eleve = e.id_eleve
    JOIN evaluations ev ON n.id_evaluation = ev.id_evaluation
    JOIN matieres m ON ev.id_matiere = m.id_matiere
    ORDER BY n.id_note DESC
    LIMIT 10
");
$dernieres_notes = $stmt->fetchAll();

$classes_sans_ens_par_niveau = [];
$total_matieres_par_niveau = [];
foreach($matieres as $matiere) {
    if(!empty($matiere['id_niveau'])) {
        $id_niveau_matiere = (int)$matiere['id_niveau'];
        $total_matieres_par_niveau[$id_niveau_matiere] = ($total_matieres_par_niveau[$id_niveau_matiere] ?? 0) + 1;
    }
}

foreach($classes as $classe) {
    $libelle_niveau_classe = $classe['niveau'] ?? '';
    $type_niveau = determinerTypeNiveau($libelle_niveau_classe);
    $est_creche_prescolaire = ($type_niveau === 'creche' || $type_niveau === 'prescolaire');
    $est_college = ($type_niveau === 'college' || $type_niveau === 'lycee');
    $total_matieres_requises = $total_matieres_par_niveau[(int)$classe['id_niveau']] ?? 0;

    if($est_creche_prescolaire) {
        $stmt = $pdo->prepare("SELECT COUNT(*) AS total FROM competences_enseignants WHERE id_classe = ?");
        $stmt->execute([$classe['id_classe']]);
        $attributions_count = (int)($stmt->fetch()['total'] ?? 0);
        $stmt_comp = $pdo->prepare("SELECT COUNT(*) AS total FROM competences WHERE id_niveau = ?");
        $stmt_comp->execute([$classe['id_niveau']]);
        $total_competences_niveau = (int)($stmt_comp->fetch()['total'] ?? 0);
        $manque = max(0, $total_competences_niveau - $attributions_count);
    } elseif($est_college) {
        $stmt = $pdo->prepare("SELECT COUNT(DISTINCT mc.id_matiere) AS total FROM matieres_classes mc JOIN matieres m ON mc.id_matiere = m.id_matiere WHERE mc.id_classe = ? AND m.id_niveau = ?");
        $stmt->execute([$classe['id_classe'], $classe['id_niveau']]);
        $matieres_attribuees = (int)($stmt->fetch()['total'] ?? 0);
        $manque = max(0, $total_matieres_requises - $matieres_attribuees);
    } else {
        $stmt = $pdo->prepare("SELECT COUNT(DISTINCT mc.id_matiere) AS total FROM matieres_classes mc JOIN matieres m ON mc.id_matiere = m.id_matiere WHERE mc.id_classe = ? AND m.id_niveau = ?");
        $stmt->execute([$classe['id_classe'], $classe['id_niveau']]);
        $attributions_count = (int)($stmt->fetch()['total'] ?? 0);
        $manque = max(0, $total_matieres_requises - $attributions_count);
    }

    if($manque > 0) {
        $cle_niveau = $libelle_niveau_classe ?: 'Niveau non défini';
        if(!isset($classes_sans_ens_par_niveau[$cle_niveau])) { $classes_sans_ens_par_niveau[$cle_niveau] = []; }
        $classe['manque_enseignants'] = $manque;
        $classe['est_college'] = $est_college;
        $classe['est_creche_prescolaire'] = $est_creche_prescolaire;
        $classes_sans_ens_par_niveau[$cle_niveau][] = $classe;
    }
}
$total_classes_sans_ens = array_sum(array_map('count', $classes_sans_ens_par_niveau));

$stats_par_niveau = [];
foreach($niveaux as $niveau) {
    $id_niveau = $niveau['id_niveau'];
    $type_niveau = determinerTypeNiveau($niveau['libelle']);
    $stats_par_niveau[$id_niveau] = [
        'libelle' => $niveau['libelle'], 'id_niveau' => $id_niveau,
        'total_classes' => 0, 'total_enseignants' => 0, 'total_eleves' => 0,
        'type_niveau' => $type_niveau,
        'est_college' => ($type_niveau === 'college' || $type_niveau === 'lycee'),
        'est_creche_prescolaire' => ($type_niveau === 'creche' || $type_niveau === 'prescolaire')
    ];
}

foreach($classes as $classe) {
    $id_niveau = $classe['id_niveau'];
    if(isset($stats_par_niveau[$id_niveau])) { $stats_par_niveau[$id_niveau]['total_classes']++; }
}

foreach($enseignants as $enseignant) {
    $id_niveau = $enseignant['id_niveau'];
    if(isset($stats_par_niveau[$id_niveau])) { $stats_par_niveau[$id_niveau]['total_enseignants']++; }
}

foreach($classes as $classe) {
    $id_niveau = $classe['id_niveau'];
    if(isset($stats_par_niveau[$id_niveau])) {
        $stmt = $pdo->prepare("SELECT COUNT(*) as total FROM inscriptions i WHERE i.id_classe = ? AND i.id_annee = (SELECT id_annee FROM annees_scolaires WHERE active = 1)");
        $stmt->execute([$classe['id_classe']]);
        $stats_par_niveau[$id_niveau]['total_eleves'] += $stmt->fetch()['total'];
    }
}
$stmt = $pdo->query("SELECT COUNT(*) as total FROM emplois_temps WHERE statut = 'ENVOYE_DIRECTEUR'");
$emplois_attente = $stmt->fetch()['total'] ?? 0;

// Infos utilisateur pour sidebar
$user_prenom = $user['prenom'] ?? $_SESSION['prenom'] ?? 'Utilisateur';
$user_nom = $user['nom'] ?? $_SESSION['nom'] ?? '';
$user_initiales = strtoupper(substr($user_prenom, 0, 1) . substr($user_nom, 0, 1));
?>
<!DOCTYPE html>
<html lang="fr">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Directeur des Études - Centre Scolaire Henri Asnath</title>

    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet">
    <link href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.5.1/css/all.min.css" rel="stylesheet">
    <link href="https://fonts.googleapis.com/css2?family=Playfair+Display:wght@700;900&family=Inter:wght@300;400;500;600;700;800&display=swap" rel="stylesheet">
</head>
<body style="font-family: 'Inter', sans-serif; background: #F1F5F9; color: #1e293b;">

<div class="d-flex" style="min-height: 100vh;">

    <!-- ===== SIDEBAR MOBILE ===== -->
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
                <a href="admin_directeur_etudes.php" class="d-flex align-items-center gap-2 px-3 py-2 rounded-3 mb-1 text-decoration-none fw-medium" style="background: rgba(212, 175, 55, 0.15); color: #D4AF37; border-left: 3px solid #D4AF37; font-size: 0.875rem;"><i class="fas fa-home" style="width: 20px; text-align: center;"></i> Tableau de bord</a>
                <a href="liste_eleves.php" class="d-flex align-items-center gap-2 px-3 py-2 rounded-3 mb-1 text-decoration-none fw-medium" style="color: rgba(255,255,255,0.65); font-size: 0.875rem;"><i class="fas fa-users" style="width: 20px; text-align: center;"></i> Élèves</a>
                
                <a href="admin_classes.php" class="d-flex align-items-center gap-2 px-3 py-2 rounded-3 mb-1 text-decoration-none fw-medium" style="color: rgba(255,255,255,0.65); font-size: 0.875rem;"><i class="fas fa-school" style="width: 20px; text-align: center;"></i> Classes</a>
                <a href="admin_matieres.php" class="d-flex align-items-center gap-2 px-3 py-2 rounded-3 mb-1 text-decoration-none fw-medium" style="color: rgba(255,255,255,0.65); font-size: 0.875rem;"><i class="fas fa-book" style="width: 20px; text-align: center;"></i> Matières</a>
                <a href="admin_competences.php" class="d-flex align-items-center gap-2 px-3 py-2 rounded-3 mb-1 text-decoration-none fw-medium" style="color: rgba(255,255,255,0.65); font-size: 0.875rem;"><i class="fas fa-tasks" style="width: 20px; text-align: center;"></i> Compétences</a>

                <p class="text-uppercase fw-bold mb-2 px-2 mt-4" style="color: rgba(212, 175, 55, 0.7); font-size: 0.65rem; letter-spacing: 0.15em;">Enseignants</p>
                <a href="liste_enseignants.php" class="d-flex align-items-center gap-2 px-3 py-2 rounded-3 mb-1 text-decoration-none fw-medium" style="color: rgba(255,255,255,0.65); font-size: 0.875rem;"><i class="fas fa-chalkboard-teacher" style="width: 20px; text-align: center;"></i> Gestion</a>
                <a href="conception_emploi.php" class="d-flex align-items-center gap-2 px-3 py-2 rounded-3 mb-1 text-decoration-none fw-medium" style="color: rgba(255,255,255,0.65); font-size: 0.875rem;"><i class="fas fa-calendar-check" style="width: 20px; text-align: center;"></i> Planning</a>

                <p class="text-uppercase fw-bold mb-2 px-2 mt-4" style="color: rgba(212, 175, 55, 0.7); font-size: 0.65rem; letter-spacing: 0.15em;">Notes & Bulletins</p>
                <a href="admin_directeur_etudes_notes.php" class="d-flex align-items-center gap-2 px-3 py-2 rounded-3 mb-1 text-decoration-none fw-medium" style="color: rgba(255,255,255,0.65); font-size: 0.875rem;"><i class="fas fa-clipboard-check" style="width: 20px; text-align: center;"></i> Validation des notes</a>
                <a href="saisie_notes_primaire.php" class="d-flex align-items-center gap-2 px-3 py-2 rounded-3 mb-1 text-decoration-none fw-medium" style="color: rgba(255,255,255,0.65); font-size: 0.875rem;"><i class="fas fa-pen-to-square" style="width: 20px; text-align: center;"></i> Saisie Notes Primaire</a>
                <a href="saisie_notes_prescolaire.php" class="d-flex align-items-center gap-2 px-3 py-2 rounded-3 mb-1 text-decoration-none fw-medium" style="color: rgba(255,255,255,0.65); font-size: 0.875rem;"><i class="fas fa-star" style="width: 20px; text-align: center;"></i> Saisie Compétences</a>
                <a href="saisie_notes_college.php" class="d-flex align-items-center gap-2 px-3 py-2 rounded-3 mb-1 text-decoration-none fw-medium" style="color: rgba(255,255,255,0.65); font-size: 0.875rem;"><i class="fas fa-graduation-cap" style="width: 20px; text-align: center;"></i> Saisie Notes Collège/Lycée</a>
                <a href="admin_conduite_eleves.php" class="d-flex align-items-center gap-2 px-3 py-2 rounded-3 mb-1 text-decoration-none fw-medium" style="color: rgba(255,255,255,0.65); font-size: 0.875rem;"><i class="fas fa-user-shield" style="width: 20px; text-align: center;"></i> Conduite des élèves</a>
                <a href="historique_notes_validees.php" class="d-flex align-items-center gap-2 px-3 py-2 rounded-3 mb-1 text-decoration-none fw-medium" style="color: rgba(255,255,255,0.65); font-size: 0.875rem;"><i class="fas fa-history" style="width: 20px; text-align: center;"></i> Historique</a>
                <a href="generation_bulletins.php" class="d-flex align-items-center gap-2 px-3 py-2 rounded-3 mb-1 text-decoration-none fw-medium" style="color: rgba(255,255,255,0.65); font-size: 0.875rem;"><i class="fas fa-file-alt" style="width: 20px; text-align: center;"></i> Génération Bulletins</a>
                <a href="admin_notifications_validation.php" class="d-flex align-items-center gap-2 px-3 py-2 rounded-3 mb-1 text-decoration-none fw-medium" style="color: rgba(255,255,255,0.65); font-size: 0.875rem;"><i class="fas fa-bell" style="width: 20px; text-align: center;"></i> Notifications Validation<?php if($stats['notifications_validation_non_lues'] > 0): ?><span class="badge rounded-pill ms-auto" style="background: #DC2626; color: white; font-size: 0.65rem;"><?= (int)$stats['notifications_validation_non_lues'] ?></span><?php endif; ?></a>
                <a href="admin_periodes.php" class="d-flex align-items-center gap-2 px-3 py-2 rounded-3 mb-1 text-decoration-none fw-medium" style="color: rgba(255,255,255,0.65); font-size: 0.875rem;"><i class="fas fa-calendar-day" style="width: 20px; text-align: center;"></i> Périodes</a>

                <p class="text-uppercase fw-bold mb-2 px-2 mt-4" style="color: rgba(212, 175, 55, 0.7); font-size: 0.65rem; letter-spacing: 0.15em;">Responsables</p>
                <a href="gestion_responsables_cycles.php" class="d-flex align-items-center gap-2 px-3 py-2 rounded-3 mb-1 text-decoration-none fw-medium" style="color: rgba(255,255,255,0.65); font-size: 0.875rem;"><i class="fas fa-user-tie" style="width: 20px; text-align: center;"></i> Responsables cycles</a>

                <p class="text-uppercase fw-bold mb-2 px-2 mt-4" style="color: rgba(212, 175, 55, 0.7); font-size: 0.65rem; letter-spacing: 0.15em;">Messagerie</p>
                <a href="admin_messagerie.php" class="d-flex align-items-center gap-2 px-3 py-2 rounded-3 mb-1 text-decoration-none fw-medium" style="color: rgba(255,255,255,0.65); font-size: 0.875rem;">
                    <i class="fas fa-envelope" style="width: 20px; text-align: center;"></i>
                    <span class="flex-grow-1">Messagerie</span>
                    <?php if($non_lus > 0): ?><span class="badge rounded-pill" style="background: #DC2626; color: white; font-size: 0.65rem;"><?= (int)$non_lus ?></span><?php endif; ?>
                </a>

                <a href="logout.php" class="d-flex align-items-center gap-2 px-3 py-2 rounded-3 mt-4 text-decoration-none fw-medium" style="color: #FCA5A5; font-size: 0.875rem;"><i class="fas fa-sign-out-alt" style="width: 20px; text-align: center;"></i> Déconnexion</a>
            </div>
        </div>
    </div>

    <!-- ===== SIDEBAR DESKTOP ===== -->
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
            <a href="admin_directeur_etudes.php" class="d-flex align-items-center gap-2 px-3 py-2 rounded-3 mb-1 text-decoration-none fw-medium" style="background: rgba(212, 175, 55, 0.15); color: #D4AF37; border-left: 3px solid #D4AF37; font-size: 0.875rem;"><i class="fas fa-home" style="width: 20px; text-align: center;"></i> Tableau de bord</a>
            <a href="liste_eleves.php" class="d-flex align-items-center gap-2 px-3 py-2 rounded-3 mb-1 text-decoration-none fw-medium" style="color: rgba(255,255,255,0.65); font-size: 0.875rem;"><i class="fas fa-users" style="width: 20px; text-align: center;"></i> Élèves</a>
            <a href="liste_enseignants.php"
              class="d-flex align-items-center gap-2 px-3 py-2 rounded-3 mb-1 text-decoration-none fw-medium" style="color: rgba(255,255,255,0.65); font-size: 0.875rem;">
                <i class="fas fa-chalkboard-teacher" style="width: 20px; text-align: center;"></i> Enseignants
            </a>
          
            <a href="admin_classes.php" class="d-flex align-items-center gap-2 px-3 py-2 rounded-3 mb-1 text-decoration-none fw-medium" style="color: rgba(255,255,255,0.65); font-size: 0.875rem;">
                <i class="fas fa-school" style="width: 20px; text-align: center;"></i>
                <span class="flex-grow-1">Classes</span>
                <span class="badge rounded-pill" style="background: rgba(212, 175, 55, 0.2); color: #E8C860; font-size: 0.65rem;"><?= (int)($stats['total_classes'] ?? 0) ?></span>
            </a>
            <a href="admin_matieres.php" class="d-flex align-items-center gap-2 px-3 py-2 rounded-3 mb-1 text-decoration-none fw-medium" style="color: rgba(255,255,255,0.65); font-size: 0.875rem;">
                <i class="fas fa-book" style="width: 20px; text-align: center;"></i>
                <span class="flex-grow-1">Matières</span>
                <span class="badge rounded-pill" style="background: rgba(212, 175, 55, 0.2); color: #E8C860; font-size: 0.65rem;"><?= (int)($stats['total_matieres'] ?? 0) ?></span>
            </a>
            <a href="admin_competences.php" class="d-flex align-items-center gap-2 px-3 py-2 rounded-3 mb-1 text-decoration-none fw-medium" style="color: rgba(255,255,255,0.65); font-size: 0.875rem;">
                <i class="fas fa-tasks" style="width: 20px; text-align: center;"></i>
                <span class="flex-grow-1">Compétences</span>
                <span class="badge rounded-pill" style="background: rgba(212, 175, 55, 0.2); color: #E8C860; font-size: 0.65rem;"><?= (int)$total_competences ?></span>
            </a>

            <p class="text-uppercase fw-bold mb-2 px-2 mt-4" style="color: rgba(212, 175, 55, 0.7); font-size: 0.65rem; letter-spacing: 0.15em;">Enseignants</p>
           
            <a href="conception_emploi.php" class="d-flex align-items-center gap-2 px-3 py-2 rounded-3 mb-1 text-decoration-none fw-medium" style="color: rgba(255,255,255,0.65); font-size: 0.875rem;">
                <i class="fas fa-calendar-check" style="width: 20px; text-align: center;"></i>
                <span class="flex-grow-1">Planning</span>
                <?php if($emplois_attente > 0): ?><span class="badge rounded-pill" style="background: #DC2626; color: white; font-size: 0.65rem;"><?= (int)$emplois_attente ?></span><?php endif; ?>
            </a>

            <p class="text-uppercase fw-bold mb-2 px-2 mt-4" style="color: rgba(212, 175, 55, 0.7); font-size: 0.65rem; letter-spacing: 0.15em;">Notes & Bulletins</p>

            <a href="admin_conduite_eleves.php" class="d-flex align-items-center gap-2 px-3 py-2 rounded-3 mb-1 text-decoration-none fw-medium" style="color: rgba(255,255,255,0.65); font-size: 0.875rem;"><i class="fas fa-user-shield" style="width: 20px; text-align: center;"></i> Conduite des élèves</a>

            <a href="generation_bulletins.php" class="d-flex align-items-center gap-2 px-3 py-2 rounded-3 mb-1 text-decoration-none fw-medium" style="color: rgba(255,255,255,0.65); font-size: 0.875rem;"><i class="fas fa-file-alt" style="width: 20px; text-align: center;"></i> Génération Bulletins</a>
            <a href="admin_notifications_validation.php" class="d-flex align-items-center gap-2 px-3 py-2 rounded-3 mb-1 text-decoration-none fw-medium" style="color: rgba(255,255,255,0.65); font-size: 0.875rem;"><i class="fas fa-bell" style="width: 20px; text-align: center;"></i> Notifications Validation<?php if($stats['notifications_validation_non_lues'] > 0): ?><span class="badge rounded-pill ms-auto" style="background: #DC2626; color: white; font-size: 0.65rem;"><?= (int)$stats['notifications_validation_non_lues'] ?></span><?php endif; ?></a>
            <a href="admin_periodes.php" class="d-flex align-items-center gap-2 px-3 py-2 rounded-3 mb-1 text-decoration-none fw-medium" style="color: rgba(255,255,255,0.65); font-size: 0.875rem;"><i class="fas fa-calendar-day" style="width: 20px; text-align: center;"></i> Périodes</a>

            <a href="saisie_notes_primaire.php" class="d-flex align-items-center gap-2 px-3 py-2 rounded-3 mb-1 text-decoration-none fw-medium" style="color: rgba(255,255,255,0.65); font-size: 0.875rem;"><i class="fas fa-pen-to-square" style="width: 20px; text-align: center;"></i> Saisie notes primaire</a>
            <a href="saisie_notes_prescolaire.php" class="d-flex align-items-center gap-2 px-3 py-2 rounded-3 mb-1 text-decoration-none fw-medium" style="color: rgba(255,255,255,0.65); font-size: 0.875rem;"><i class="fas fa-star" style="width: 20px; text-align: center;"></i> Saisie compétences</a>
            <a href="saisie_notes_college.php" class="d-flex align-items-center gap-2 px-3 py-2 rounded-3 mb-1 text-decoration-none fw-medium" style="color: rgba(255,255,255,0.65); font-size: 0.875rem;"><i class="fas fa-graduation-cap" style="width: 20px; text-align: center;"></i> Saisie notes collège/Lycée</a>

            <p class="text-uppercase fw-bold mb-2 px-2 mt-4" style="color: rgba(212, 175, 55, 0.7); font-size: 0.65rem; letter-spacing: 0.15em;">Responsables</p>
            <a href="gestion_responsables_cycles.php" class="d-flex align-items-center gap-2 px-3 py-2 rounded-3 mb-1 text-decoration-none fw-medium" style="color: rgba(255,255,255,0.65); font-size: 0.875rem;"><i class="fas fa-user-tie" style="width: 20px; text-align: center;"></i> Responsables cycles</a>

<a href="admin_parents.php" class="d-flex align-items-center gap-2 px-3 py-2 rounded-3 mb-1 text-decoration-none fw-medium" style="color: rgba(255,255,255,0.65); font-size: 0.875rem;"><i class="fas fa-users" style="width: 20px; text-align: center;"></i> Liste des parents</a>


            <p class="text-uppercase fw-bold mb-2 px-2 mt-4" style="color: rgba(212, 175, 55, 0.7); font-size: 0.65rem; letter-spacing: 0.15em;">Messagerie</p>
            <a href="admin_messagerie.php" class="d-flex align-items-center gap-2 px-3 py-2 rounded-3 mb-1 text-decoration-none fw-medium" style="color: rgba(255,255,255,0.65); font-size: 0.875rem;">
                <i class="fas fa-envelope" style="width: 20px; text-align: center;"></i>
                <span class="flex-grow-1">Messagerie</span>
                <?php if($non_lus > 0): ?><span class="badge rounded-pill" style="background: #DC2626; color: white; font-size: 0.65rem;"><?= (int)$non_lus ?></span><?php endif; ?>
            </a>
        </nav>

        <div class="p-3 border-top border-white border-opacity-10">
            <a href="logout.php" class="d-flex align-items-center gap-2 px-3 py-2 rounded-3 text-decoration-none fw-medium" style="color: #FCA5A5; font-size: 0.875rem;"><i class="fas fa-sign-out-alt" style="width: 20px; text-align: center;"></i> Déconnexion</a>
        </div>
    </aside>

    <!-- ===== CONTENU PRINCIPAL ===== -->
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
                            <i class="fas fa-graduation-cap me-2" style="color: #D4AF37;"></i>
                            Directeur des Études
                        </h4>
                        <p class="text-secondary small mb-0">
                            <i class="fas fa-calendar-alt me-1" style="color: #D4AF37;"></i>
                            <?php
                            $jours_fr = ['Sunday'=>'Dimanche','Monday'=>'Lundi','Tuesday'=>'Mardi','Wednesday'=>'Mercredi','Thursday'=>'Jeudi','Friday'=>'Vendredi','Saturday'=>'Samedi'];
                            $mois_fr  = ['January'=>'Janvier','February'=>'Février','March'=>'Mars','April'=>'Avril','May'=>'Mai','June'=>'Juin','July'=>'Juillet','August'=>'Août','September'=>'Septembre','October'=>'Octobre','November'=>'Novembre','December'=>'Décembre'];
                            echo $jours_fr[date('l')] . ' ' . date('d') . ' ' . $mois_fr[date('F')] . ' ' . date('Y');
                            ?>
                            <?php if($annee_active): ?>
                            <span class="badge rounded-pill ms-2 fw-semibold"
                                  style="background: rgba(10, 37, 64, 0.08); color: #0A2540;">
                                <span class="d-inline-block rounded-circle me-1" style="width:6px; height:6px; background:#10B981;"></span>
                                <?= htmlspecialchars($annee_active['libelle']) ?>
                            </span>
                            <?php endif; ?>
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

            <!-- ===== STATISTIQUES GÉNÉRALES ===== -->
            <div class="row g-3 mb-4">
                <div class="col-6 col-md-4 col-lg">
                    <div class="card border-0 rounded-4 shadow-sm p-3 h-100 text-center">
                        <div class="d-flex justify-content-center mb-2">
                            <div class="d-flex align-items-center justify-content-center rounded-3"
                                 style="width: 48px; height: 48px; background: rgba(59, 130, 246, 0.12); color: #2563EB; font-size: 1.3rem;">
                                <i class="fas fa-users"></i>
                            </div>
                        </div>
                        <div class="fw-black" style="font-size: 1.85rem; color: #0A2540; letter-spacing: -0.5px;"><?= (int)$stats['total_eleves'] ?></div>
                        <div class="small text-secondary fw-semibold">Élèves</div>
                    </div>
                </div>
                <div class="col-6 col-md-4 col-lg">
                    <div class="card border-0 rounded-4 shadow-sm p-3 h-100 text-center">
                        <div class="d-flex justify-content-center mb-2">
                            <div class="d-flex align-items-center justify-content-center rounded-3"
                                 style="width: 48px; height: 48px; background: rgba(16, 185, 129, 0.12); color: #059669; font-size: 1.3rem;">
                                <i class="fas fa-school"></i>
                            </div>
                        </div>
                        <div class="fw-black" style="font-size: 1.85rem; color: #059669; letter-spacing: -0.5px;"><?= (int)$stats['total_classes'] ?></div>
                        <div class="small text-secondary fw-semibold">Classes</div>
                    </div>
                </div>
                <div class="col-6 col-md-4 col-lg">
                    <div class="card border-0 rounded-4 shadow-sm p-3 h-100 text-center">
                        <div class="d-flex justify-content-center mb-2">
                            <div class="d-flex align-items-center justify-content-center rounded-3"
                                 style="width: 48px; height: 48px; background: rgba(245, 158, 11, 0.12); color: #D97706; font-size: 1.3rem;">
                                <i class="fas fa-chalkboard-teacher"></i>
                            </div>
                        </div>
                        <div class="fw-black" style="font-size: 1.85rem; color: #D97706; letter-spacing: -0.5px;"><?= (int)$stats['total_enseignants'] ?></div>
                        <div class="small text-secondary fw-semibold">Enseignants</div>
                    </div>
                </div>
                <div class="col-6 col-md-4 col-lg">
                    <div class="card border-0 rounded-4 shadow-sm p-3 h-100 text-center">
                        <div class="d-flex justify-content-center mb-2">
                            <div class="d-flex align-items-center justify-content-center rounded-3"
                                 style="width: 48px; height: 48px; background: rgba(139, 92, 246, 0.12); color: #7C3AED; font-size: 1.3rem;">
                                <i class="fas fa-book"></i>
                            </div>
                        </div>
                        <div class="fw-black" style="font-size: 1.85rem; color: #7C3AED; letter-spacing: -0.5px;"><?= (int)$stats['total_matieres'] ?></div>
                        <div class="small text-secondary fw-semibold">Matières</div>
                    </div>
                </div>
                <div class="col-6 col-md-4 col-lg">
                    <div class="card border-0 rounded-4 shadow-sm p-3 h-100 text-center">
                        <div class="d-flex justify-content-center mb-2">
                            <div class="d-flex align-items-center justify-content-center rounded-3"
                                 style="width: 48px; height: 48px; background: rgba(220, 38, 38, 0.12); color: #DC2626; font-size: 1.3rem;">
                                <i class="fas fa-clipboard-list"></i>
                            </div>
                        </div>
                        <div class="fw-black" style="font-size: 1.85rem; color: #DC2626; letter-spacing: -0.5px;"><?= (int)$stats['total_notes'] ?></div>
                        <div class="small text-secondary fw-semibold">Notes saisies</div>
                    </div>
                </div>
            </div>

            <!-- ===== STATISTIQUES PAR NIVEAU ===== -->
            <div class="card border-0 rounded-4 shadow-sm mb-4">
                <div class="card-body p-4">
                    <h6 class="fw-bold mb-3" style="color: #0A2540;">
                        <i class="fas fa-layer-group me-2" style="color: #D4AF37;"></i> Statistiques par niveau
                    </h6>
                    <div class="row g-3">
                        <?php foreach($stats_par_niveau as $id_niveau => $stat):
                            $badge_class = $stat['type_niveau'] ?? determinerTypeNiveau($stat['libelle']);
                            $type_affichage = libelleTypeNiveau($stat['libelle']);
                            $couleurs = [
                                'creche' => ['#FCE7F3', '#9F1239'],
                                'prescolaire' => ['#EDE9FE', '#5B21B6'],
                                'primaire' => ['#DBEAFE', '#1E40AF'],
                                'college' => ['#DCFCE7', '#166534'],
                                'lycee' => ['#FEF3C7', '#92400E'],
                            ];
                            $c = $couleurs[$badge_class] ?? $couleurs['primaire'];
                        ?>
                        <div class="col-md-3 col-6">
                            <div class="p-3 rounded-3 h-100" style="background: #F8FAFC; border: 1px solid #E2E8F0;">
                                <div class="fw-bold text-center mb-2" style="color: #0A2540;">
                                    <?= htmlspecialchars($stat['libelle']) ?>
                                    <span class="badge rounded-pill fw-semibold ms-1"
                                          style="background: <?= $c[0] ?>; color: <?= $c[1] ?>; font-size: 0.6rem; padding: 3px 8px;">
                                        <?= htmlspecialchars($type_affichage) ?>
                                    </span>
                                </div>
                                <div class="row text-center">
                                    <div class="col-4">
                                        <div class="fw-black" style="color: #0A2540; font-size: 1.1rem;"><?= (int)$stat['total_classes'] ?></div>
                                        <div class="small text-secondary">Classes</div>
                                    </div>
                                    <div class="col-4">
                                        <div class="fw-black" style="color: #0A2540; font-size: 1.1rem;"><?= (int)$stat['total_enseignants'] ?></div>
                                        <div class="small text-secondary">Ens.</div>
                                    </div>
                                    <div class="col-4">
                                        <div class="fw-black" style="color: #0A2540; font-size: 1.1rem;"><?= (int)$stat['total_eleves'] ?></div>
                                        <div class="small text-secondary">Élèves</div>
                                    </div>
                                </div>
                            </div>
                        </div>
                        <?php endforeach; ?>
                    </div>
                </div>
            </div>

            <!-- ===== ENSEIGNANTS PAR NIVEAU ===== -->
            <div class="card border-0 rounded-4 shadow-sm mb-4">
                <div class="card-body p-4">
                    <div class="d-flex justify-content-between align-items-center mb-3">
                        <h6 class="fw-bold mb-0" style="color: #0A2540;">
                            <i class="fas fa-chalkboard-teacher me-2" style="color: #D4AF37;"></i>
                            Enseignants par niveau
                        </h6>
                        <span class="badge rounded-pill fw-semibold"
                              style="background: rgba(10, 37, 64, 0.08); color: #0A2540; font-size: 0.75rem; padding: 6px 14px;">
                            <?= (int)$stats['total_enseignants'] ?> enseignants
                        </span>
                    </div>

                    <?php if(!empty($enseignants_groupes)): ?>
                        <?php foreach($enseignants_groupes as $niveau => $enseignants_list): ?>
                        <div class="mb-4">
                            <h6 class="fw-bold mb-3 pb-2 border-bottom" style="color: #B8941F; border-color: #E2E8F0 !important;">
                                <i class="fas fa-layer-group me-1"></i>
                                <?= htmlspecialchars($niveau) ?>
                                <span class="badge rounded-pill fw-semibold ms-2"
                                      style="background: rgba(212, 175, 55, 0.15); color: #B8941F; font-size: 0.7rem; padding: 4px 12px;">
                                    <?= count($enseignants_list) ?> enseignant(s)
                                </span>
                            </h6>
                            <div class="row g-3">
                                <?php foreach($enseignants_list as $enseignant): ?>
                                <div class="col-md-6 col-lg-4">
                                    <div class="rounded-3 p-3 h-100" style="background: #F8FAFC; border: 1px solid #E2E8F0; border-left: 4px solid #D4AF37;">
                                        <div class="d-flex align-items-start gap-3">
                                            <div class="d-flex align-items-center justify-content-center rounded-circle flex-shrink-0 fw-bold"
                                                 style="width: 48px; height: 48px; background: rgba(212, 175, 55, 0.15); color: #B8941F; font-size: 1.1rem; border: 1px solid rgba(212, 175, 55, 0.3);">
                                                <?= strtoupper(substr($enseignant['prenom'] ?? 'A', 0, 1) . substr($enseignant['nom'] ?? 'U', 0, 1)) ?>
                                            </div>
                                            <div class="flex-grow-1 min-w-0">
                                                <h6 class="mb-1 fw-bold" style="color: #0A2540; font-size: 0.9rem;">
                                                    <?= htmlspecialchars(($enseignant['prenom'] ?? '') . ' ' . ($enseignant['nom'] ?? '')) ?>
                                                </h6>
                                                <div class="small text-secondary">
                                                    <i class="fas fa-id-card me-1"></i><?= htmlspecialchars($enseignant['matricule'] ?? '-') ?>
                                                </div>
                                                <div class="small text-secondary text-truncate">
                                                    <i class="fas fa-envelope me-1"></i><?= htmlspecialchars($enseignant['email'] ?? '-') ?>
                                                </div>
                                                <div class="small text-secondary">
                                                    <i class="fas fa-phone me-1"></i><?= htmlspecialchars($enseignant['telephone'] ?? '-') ?>
                                                </div>
                                                <div class="mt-2 d-flex flex-wrap gap-1">
                                                    <span class="badge rounded-pill fw-semibold"
                                                          style="background: #DCFCE7; color: #166534; font-size: 0.6rem; padding: 3px 8px;">Actif</span>
                                                    <span class="badge rounded-pill fw-semibold"
                                                          style="background: rgba(212, 175, 55, 0.15); color: #B8941F; font-size: 0.6rem; padding: 3px 8px;">
                                                        <?= htmlspecialchars($niveau) ?>
                                                    </span>
                                                </div>
                                            </div>
                                        </div>
                                    </div>
                                </div>
                                <?php endforeach; ?>
                            </div>
                        </div>
                        <?php endforeach; ?>
                    <?php else: ?>
                        <div class="text-center py-4 text-secondary">
                            <i class="fas fa-chalkboard-teacher" style="font-size: 2rem; color: #CBD5E1;"></i>
                            <p class="mt-2 mb-0 small fw-semibold">Aucun enseignant enregistré</p>
                        </div>
                    <?php endif; ?>
                </div>
            </div>

            <!-- ===== ENSEIGNANTS AVEC LEURS CLASSES ===== -->
            <div class="card border-0 rounded-4 shadow-sm mb-4">
                <div class="card-body p-4">
                    <div class="d-flex justify-content-between align-items-center mb-3">
                        <h6 class="fw-bold mb-0" style="color: #0A2540;">
                            <i class="fas fa-users-cog me-2" style="color: #D4AF37;"></i>
                            Enseignants et leurs classes
                        </h6>
                        <span class="badge rounded-pill fw-semibold"
                              style="background: rgba(10, 37, 64, 0.08); color: #0A2540; font-size: 0.75rem; padding: 6px 14px;">
                            <?= (int)($stats['total_attributions'] ?? 0) ?> attributions
                        </span>
                    </div>

                    <?php if(!empty($enseignants_avec_classes)): ?>
                    <div class="accordion" id="accordionEnseignants">
                        <?php $acc_index = 0; ?>
                        <?php foreach($enseignants_avec_classes as $niveau => $enseignants_list): ?>
                        <div class="accordion-item border-0 rounded-4 mb-2" style="background: #F8FAFC;">
                            <h2 class="accordion-header" id="heading-<?= $acc_index ?>">
                                <button class="accordion-button <?= $acc_index > 0 ? 'collapsed' : '' ?> rounded-4 fw-semibold"
                                        type="button" data-bs-toggle="collapse" data-bs-target="#collapse-<?= $acc_index ?>"
                                        aria-expanded="<?= $acc_index === 0 ? 'true' : 'false' ?>"
                                        style="background: #F8FAFC; color: #0A2540;">
                                    <i class="fas fa-layer-group me-2" style="color: #D4AF37;"></i>
                                    <?= htmlspecialchars($niveau) ?>
                                    <span class="badge rounded-pill fw-semibold ms-2"
                                          style="background: rgba(212, 175, 55, 0.15); color: #B8941F; font-size: 0.65rem; padding: 4px 12px;">
                                        <?= count($enseignants_list) ?> enseignant(s)
                                    </span>
                                </button>
                            </h2>
                            <div id="collapse-<?= $acc_index ?>" class="accordion-collapse collapse <?= $acc_index === 0 ? 'show' : '' ?>"
                                 data-bs-parent="#accordionEnseignants">
                                <div class="accordion-body p-3">
                                    <div class="row g-3">
                                        <?php foreach($enseignants_list as $enseignant): ?>
                                        <?php
                                            $affectations_par_classe = [];
                                            foreach($enseignant['affectations'] as $affectation) {
                                                $affectations_par_classe[$affectation['classe']][] = $affectation;
                                            }
                                        ?>
                                        <div class="col-12 col-xl-6">
                                            <div class="h-100 rounded-4 overflow-hidden" style="background: #FFFFFF; border: 1px solid #E2E8F0; box-shadow: 0 4px 14px rgba(15, 23, 42, 0.04);">
                                                <div class="d-flex align-items-center gap-3 p-3" style="background: linear-gradient(120deg, #F8FAFC 0%, #FFFFFF 100%); border-bottom: 1px solid #EEF2F7;">
                                                    <div class="d-flex align-items-center justify-content-center rounded-circle flex-shrink-0 fw-bold"
                                                         style="width: 46px; height: 46px; background: #E8EEF7; color: #0A2540;">
                                                        <?= htmlspecialchars(strtoupper(substr($enseignant['prenom'] ?? 'A', 0, 1) . substr($enseignant['nom'] ?? 'U', 0, 1))) ?>
                                                    </div>
                                                    <div class="min-w-0 flex-grow-1">
                                                        <div class="fw-bold text-truncate" style="color: #0A2540;">
                                                            <?= htmlspecialchars(($enseignant['prenom'] ?? '') . ' ' . ($enseignant['nom'] ?? '')) ?>
                                                        </div>
                                                        <div class="small text-secondary">
                                                            <i class="fas fa-id-card me-1"></i><?= htmlspecialchars($enseignant['matricule'] ?? '-') ?>
                                                        </div>
                                                    </div>
                                                    <span class="badge rounded-pill fw-semibold flex-shrink-0"
                                                          style="background: #EEF2FF; color: #4338CA;">
                                                        <?= count($enseignant['affectations']) ?> matière(s)
                                                    </span>
                                                </div>
                                                <div class="p-3">
                                                    <?php if(!empty($affectations_par_classe)): ?>
                                                        <?php foreach($affectations_par_classe as $classe_libelle => $affectations_classe): ?>
                                                        <div class="mb-3">
                                                            <div class="small fw-bold mb-2" style="color: #475569;">
                                                                <i class="fas fa-school me-1" style="color: #D4AF37;"></i><?= htmlspecialchars($classe_libelle) ?>
                                                            </div>
                                                            <div class="d-flex flex-wrap gap-2">
                                                                <?php foreach($affectations_classe as $affectation): ?>
                                                                <span class="d-inline-flex align-items-center gap-2 rounded-3 px-2 py-1"
                                                                      style="background: #EFF6FF; color: #1E40AF; border: 1px solid #DBEAFE; font-size: 0.78rem;">
                                                                    <i class="fas fa-book-open"></i>
                                                                    <span class="fw-semibold"><?= htmlspecialchars($affectation['matiere']) ?></span>
                                                                    <span class="text-secondary">Coeff. <?= htmlspecialchars((string)$affectation['coefficient']) ?></span>
                                                                </span>
                                                                <?php endforeach; ?>
                                                            </div>
                                                        </div>
                                                        <?php endforeach; ?>
                                                    <?php else: ?>
                                                        <div class="small text-secondary py-2">
                                                            <i class="fas fa-info-circle me-1"></i>Aucune matière attribuée dans ce cycle.
                                                        </div>
                                                    <?php endif; ?>
                                                </div>
                                            </div>
                                        </div>
                                        <?php endforeach; ?>
                                    </div>
                                </div>
                            </div>
                        </div>
                        <?php $acc_index++; ?>
                        <?php endforeach; ?>
                    </div>
                    <?php else: ?>
                        <div class="text-center py-4 text-secondary">
                            <i class="fas fa-users-cog" style="font-size: 2rem; color: #CBD5E1;"></i>
                            <p class="mt-2 mb-0 small fw-semibold">Aucun enseignant attribué à une classe</p>
                        </div>
                    <?php endif; ?>
                </div>
            </div>

            <!-- ===== ONGLETS PAR NIVEAU ===== -->
            <div class="card border-0 rounded-4 shadow-sm mb-4">
                <div class="card-body p-2">
                    <ul class="nav nav-pills nav-fill gap-2" role="tablist">
                        <?php 
                        $first = true;
                        foreach($niveaux as $niveau): 
                            $id_niveau = $niveau['id_niveau'];
                            $count_classes = $stats_par_niveau[$id_niveau]['total_classes'] ?? 0;
                        ?>
                        <li class="nav-item" role="presentation">
                            <button class="nav-link rounded-3 fw-semibold <?= $first ? 'active' : '' ?>" 
                                    id="tab-<?= $id_niveau ?>" 
                                    data-bs-toggle="tab" 
                                    data-bs-target="#niveau-<?= $id_niveau ?>" 
                                    type="button" 
                                    role="tab"
                                    style="<?= $first ? 'background: linear-gradient(135deg, #D4AF37 0%, #B8941F 100%); color: white;' : 'color: #64748B;' ?>">
                                <i class="fas fa-layer-group me-1"></i>
                                <?= htmlspecialchars($niveau['libelle']) ?>
                                <span class="badge rounded-pill ms-1"
                                      style="<?= $first ? 'background: rgba(255,255,255,0.25); color: white;' : 'background: #F1F5F9; color: #475569;' ?>">
                                    <?= $count_classes ?>
                                </span>
                            </button>
                        </li>
                        <?php 
                            $first = false;
                        endforeach; 
                        ?>
                    </ul>
                </div>
            </div>

            <div class="tab-content">
                <?php 
                $first = true;
                foreach($niveaux as $niveau): 
                    $id_niveau = $niveau['id_niveau'];
                    $niveau_libelle = $niveau['libelle'];
                    $matieres_niveau = $matieres_par_niveau[(int)$id_niveau] ?? [];
                    
                    $classes_niveau = array_filter($classes, function($c) use ($id_niveau) { return $c['id_niveau'] == $id_niveau; });
                    $enseignants_niveau = array_filter($enseignants, function($e) use ($id_niveau) { return $e['id_niveau'] == $id_niveau; });
                    $attributions_niveau = isset($attributions_par_niveau[$niveau_libelle]) ? $attributions_par_niveau[$niveau_libelle] : [];
                    $classes_sans_ens_niveau = isset($classes_sans_ens_par_niveau[$niveau_libelle]) ? $classes_sans_ens_par_niveau[$niveau_libelle] : [];
                    
                    $type_niveau = determinerTypeNiveau($niveau_libelle);
                    $est_college = ($type_niveau === 'college' || $type_niveau === 'lycee');
                    $est_creche_prescolaire = ($type_niveau === 'creche' || $type_niveau === 'prescolaire');
                    $type_niveau_affichage = libelleTypeNiveau($niveau_libelle);

                    $attributions_competences = [];
                    if($est_creche_prescolaire) {
                        $stmt_comp_attr = $pdo->prepare("
                            SELECT ce.*, c.libelle AS competence_libelle, e.nom AS enseignant_nom, e.prenom AS enseignant_prenom, cl.libelle AS classe_libelle
                            FROM competences_enseignants ce
                            JOIN competences c ON ce.id_competence = c.id_competence
                            JOIN enseignants e ON ce.id_enseignant = e.id_enseignant
                            JOIN classes cl ON ce.id_classe = cl.id_classe
                            WHERE c.id_niveau = ?
                            ORDER BY c.libelle, e.nom
                        ");
                        $stmt_comp_attr->execute([$id_niveau]);
                        $attributions_competences = $stmt_comp_attr->fetchAll();
                    }

                    if($est_college) {
                        $info_texte = 'Sélectionnez une ou plusieurs matières. Chaque matière d\'une classe doit avoir un seul enseignant.';
                    } elseif($est_creche_prescolaire) {
                        $info_texte = 'En Crèche et au Préscolaire, sélectionnez une ou plusieurs compétences à attribuer à l\'enseignant. Chaque compétence d\'une classe doit avoir un seul enseignant.';
                    } else {
                        $info_texte = 'En Primaire, sélectionnez une ou plusieurs matières. Chaque matière d\'une classe doit avoir un seul enseignant.';
                    }
                ?>
                <div class="tab-pane fade <?= $first ? 'show active' : '' ?>" id="niveau-<?= $id_niveau ?>" role="tabpanel">
                    
                    <!-- Attribuer un enseignant -->
                    <div class="card border-0 rounded-4 shadow-sm mb-4 overflow-hidden">
                        <div class="px-4 py-3 d-flex align-items-center justify-content-between flex-wrap gap-2"
                             style="background: linear-gradient(115deg, #0A2540 0%, #163B5C 100%);">
                            <div class="d-flex align-items-center gap-3">
                                <div class="d-flex align-items-center justify-content-center rounded-3"
                                     style="width: 42px; height: 42px; background: rgba(212, 175, 55, 0.18); color: #E7C85A; font-size: 1.1rem;">
                                    <i class="fas fa-user-plus"></i>
                                </div>
                                <div>
                                    <h6 class="fw-bold mb-0 text-white">Attribuer un enseignant</h6>
                                    <div class="small" style="color: #CBD5E1;"><?= htmlspecialchars($niveau_libelle) ?></div>
                                </div>
                            </div>
                            <span class="badge rounded-pill fw-semibold"
                                  style="background: <?= $est_college ? '#DCFCE7' : ($est_creche_prescolaire ? '#DBEAFE' : '#FEF3C7') ?>;
                                         color: <?= $est_college ? '#166534' : ($est_creche_prescolaire ? '#1E40AF' : '#92400E') ?>;
                                         padding: 7px 13px;">
                                <?= htmlspecialchars($type_niveau_affichage) ?> — <?= $est_creche_prescolaire ? 'Compétences' : 'Matières' ?>
                            </span>
                        </div>
                        <div class="card-body p-4">
                            <div class="mb-3">
                                <div class="fw-bold mb-1" style="color: #0A2540;">Nouvelle affectation</div>
                                <div class="small text-secondary">Choisissez une classe, un enseignant et plusieurs <?= $est_creche_prescolaire ? 'compétences' : 'matières' ?> disponibles pour ce cycle.</div>
                            </div>

                            <div class="alert border-0 rounded-4 d-flex align-items-center mb-3"
                                 style="background: #EFF6FF; color: #1E40AF; border-left: 4px solid #2563EB !important; padding: 12px 16px;">
                                <i class="fas fa-circle-info me-2"></i>
                                <span class="small fw-medium"><?= $info_texte ?></span>
                            </div>

                            <form method="POST" id="formAttribution-<?= $id_niveau ?>" class="rounded-4 p-3 p-lg-4"
                                  style="background: #F8FAFC; border: 1px solid #E8EDF4;">
                                <input type="hidden" name="action" value="attribuer_enseignant">
                                <div class="row g-3 align-items-end">
                                    <div class="col-md-3">
                                        <label class="form-label fw-semibold small text-uppercase" style="color: #0A2540; letter-spacing: 0.05em;">Classe *</label>
                                        <select name="id_classe" class="form-select rounded-3 shadow-sm" style="padding: 11px 14px; border-color: #E2E8F0;" required>
                                            <option value="">-- Sélectionner --</option>
                                            <?php foreach($classes_niveau as $classe): ?>
                                            <option value="<?= $classe['id_classe'] ?>"><?= htmlspecialchars($classe['libelle']) ?></option>
                                            <?php endforeach; ?>
                                        </select>
                                    </div>
                                    <div class="col-md-3">
                                        <label class="form-label fw-semibold small text-uppercase" style="color: #0A2540; letter-spacing: 0.05em;">Enseignant *</label>
                                        <select name="id_enseignant" class="form-select rounded-3 shadow-sm" style="padding: 11px 14px; border-color: #E2E8F0;" required>
                                            <option value="">-- Sélectionner --</option>
                                            <?php foreach($enseignants_niveau as $ens): ?>
                                            <option value="<?= $ens['id_enseignant'] ?>">
                                                <?= htmlspecialchars($ens['prenom'] . ' ' . $ens['nom']) ?> (<?= htmlspecialchars($ens['matricule']) ?>)
                                            </option>
                                            <?php endforeach; ?>
                                        </select>
                                    </div>
                                    <div class="col-md-4">
                                        <?php if($est_creche_prescolaire): ?>
                                        <label class="form-label fw-semibold small text-uppercase" style="color: #0A2540; letter-spacing: 0.05em;">Compétences *</label>
                                        <select name="id_competence[]" class="form-select rounded-3 shadow-sm" style="padding: 10px 14px; border-color: #E2E8F0;" multiple size="5" required>
                                            <?php
                                            $stmt_comp = $pdo->prepare("SELECT * FROM competences WHERE id_niveau = ? ORDER BY libelle");
                                            $stmt_comp->execute([$id_niveau]);
                                            foreach($stmt_comp->fetchAll() as $comp):
                                            ?>
                                            <option value="<?= $comp['id_competence'] ?>"><?= htmlspecialchars($comp['libelle']) ?></option>
                                            <?php endforeach; ?>
                                        </select>
                                        <?php else: ?>
                                        <label class="form-label fw-semibold small text-uppercase" style="color: #0A2540; letter-spacing: 0.05em;">Matières *</label>
                                        <select name="id_matiere[]" class="form-select rounded-3 shadow-sm" style="padding: 10px 14px; border-color: #E2E8F0;" multiple size="5" required>
                                            <?php foreach($matieres_niveau as $mat): ?>
                                            <option value="<?= (int)$mat['id_matiere'] ?>"><?= htmlspecialchars($mat['libelle']) ?> (Coeff: <?= htmlspecialchars((string)$mat['coefficient']) ?>)</option>
                                            <?php endforeach; ?>
                                        </select>
                                        <?php endif; ?>
                                        <small class="text-secondary d-block mt-2"><i class="fas fa-lightbulb me-1" style="color: #D4AF37;"></i>Maintenez Ctrl (Windows) ou Cmd (Mac) pour sélectionner plusieurs éléments.</small>
                                    </div>
                                    <div class="col-md-2">
                                        <button type="submit" class="btn w-100 rounded-3 fw-semibold"
                                                style="background: linear-gradient(135deg, #D4AF37 0%, #B8941F 100%); color: white; border: none; padding: 12px 14px; box-shadow: 0 5px 12px rgba(184, 148, 31, 0.2);">
                                            <i class="fas fa-check me-1"></i> Attribuer
                                        </button>
                                    </div>
                                </div>
                            </form>
                        </div>
                    </div>

                    <!-- Liste des attributions -->
                    <div class="card border-0 rounded-4 shadow-sm mb-4">
                        <div class="card-body p-4">
                            <div class="d-flex justify-content-between align-items-center mb-3">
                                <h6 class="fw-bold mb-0" style="color: #0A2540;">
                                    <i class="fas fa-list me-2" style="color: #D4AF37;"></i>
                                    Attributions - <?= htmlspecialchars($niveau_libelle) ?>
                                </h6>
                                <span class="badge rounded-pill fw-semibold"
                                      style="background: rgba(10, 37, 64, 0.08); color: #0A2540; font-size: 0.75rem; padding: 6px 14px;">
                                    <?= count($attributions_niveau) + count($attributions_competences) ?> attribution(s)
                                </span>
                            </div>

                            <?php if(count($attributions_niveau) > 0 || count($attributions_competences) > 0): ?>
                            <div class="table-responsive">
                                <table class="table table-hover align-middle mb-0">
                                    <thead>
                                        <tr>
                                            <th style="background: #0A2540; color: white; font-size: 0.7rem; text-transform: uppercase; padding: 12px 15px; border: none;">Classe</th>
                                            <th style="background: #0A2540; color: white; font-size: 0.7rem; text-transform: uppercase; padding: 12px 15px; border: none;"><?= $est_creche_prescolaire ? 'Compétence' : 'Matière' ?></th>
                                            <th style="background: #0A2540; color: white; font-size: 0.7rem; text-transform: uppercase; padding: 12px 15px; border: none;">Enseignant</th>
                                            <th style="background: #0A2540; color: white; font-size: 0.7rem; text-transform: uppercase; padding: 12px 15px; border: none;">Type</th>
                                            <th style="background: #0A2540; color: white; font-size: 0.7rem; text-transform: uppercase; padding: 12px 15px; border: none; text-align: right;">Action</th>
                                        </tr>
                                    </thead>
                                    <tbody>
                                        <?php if($est_creche_prescolaire): ?>
                                            <?php foreach($attributions_competences as $attr): ?>
                                            <tr>
                                                <td><strong style="color: #0A2540;"><?= htmlspecialchars($attr['classe_libelle']) ?></strong></td>
                                                <td>
                                                    <span class="badge rounded-pill fw-semibold"
                                                          style="background: #DBEAFE; color: #1E40AF; font-size: 0.7rem; padding: 5px 12px;">
                                                        <?= htmlspecialchars($attr['competence_libelle']) ?>
                                                    </span>
                                                </td>
                                                <td><?= htmlspecialchars($attr['enseignant_prenom'] . ' ' . $attr['enseignant_nom']) ?></td>
                                                <td>
                                                    <span class="badge rounded-pill fw-semibold"
                                                          style="background: #DBEAFE; color: #1E40AF; font-size: 0.7rem; padding: 5px 12px;">
                                                        <?= htmlspecialchars($type_niveau_affichage) ?>
                                                    </span>
                                                </td>
                                                <td class="text-end">
                                                    <form method="POST" style="display:inline;">
                                                        <input type="hidden" name="action" value="supprimer_attribution_competence">
                                                        <input type="hidden" name="id_competence_enseignant" value="<?= $attr['id_competence_enseignant'] ?>">
                                                        <button type="submit" class="btn btn-sm rounded-3"
                                                                style="background: #FEE2E2; color: #991B1B; border: none; padding: 6px 10px;"
                                                                onclick="return confirm('Supprimer cette attribution ?')">
                                                            <i class="fas fa-trash"></i>
                                                        </button>
                                                    </form>
                                                </td>
                                            </tr>
                                            <?php endforeach; ?>
                                        <?php else: ?>
                                            <?php foreach($attributions_niveau as $attr): 
                                                $est_college_attr = estNiveauCollege($attr['niveau_libelle'] ?? '');
                                                $is_general = $attr['matiere'] == 'Toutes matières';
                                                $type_attr = libelleTypeNiveau($attr['niveau_libelle'] ?? '');
                                            ?>
                                            <tr>
                                                <td><strong style="color: #0A2540;"><?= htmlspecialchars($attr['classe']) ?></strong></td>
                                                <td>
                                                    <?php if($is_general): ?>
                                                        <span class="badge rounded-pill fw-semibold"
                                                              style="background: #FEF3C7; color: #92400E; font-size: 0.7rem; padding: 5px 12px;">
                                                            Toutes matières
                                                        </span>
                                                    <?php else: ?>
                                                        <span class="badge rounded-pill fw-semibold"
                                                              style="background: #DCFCE7; color: #166534; font-size: 0.7rem; padding: 5px 12px;">
                                                            <?= htmlspecialchars($attr['matiere']) ?>
                                                        </span>
                                                    <?php endif; ?>
                                                </td>
                                                <td><?= htmlspecialchars($attr['enseignant_prenom'] . ' ' . $attr['enseignant_nom']) ?></td>
                                                <td>
                                                    <span class="badge rounded-pill fw-semibold"
                                                          style="background: <?= $est_college_attr ? '#DCFCE7' : '#FEF3C7' ?>; 
                                                                 color: <?= $est_college_attr ? '#166534' : '#92400E' ?>; 
                                                                 font-size: 0.7rem; padding: 5px 12px;">
                                                        <?= htmlspecialchars($type_attr) ?>
                                                    </span>
                                                </td>
                                                <td class="text-end">
                                                    <form method="POST" style="display:inline;">
                                                        <input type="hidden" name="action" value="supprimer_attribution">
                                                        <input type="hidden" name="id_matiere" value="<?= $attr['id_matiere'] ?>">
                                                        <input type="hidden" name="id_classe" value="<?= $attr['id_classe'] ?>">
                                                        <button type="submit" class="btn btn-sm rounded-3"
                                                                style="background: #FEE2E2; color: #991B1B; border: none; padding: 6px 10px;"
                                                                onclick="return confirm('Supprimer cette attribution ?')">
                                                            <i class="fas fa-trash"></i>
                                                        </button>
                                                    </form>
                                                </td>
                                            </tr>
                                            <?php endforeach; ?>
                                        <?php endif; ?>
                                    </tbody>
                                </table>
                            </div>
                            <?php else: ?>
                            <div class="text-center py-4 text-secondary">
                                <i class="fas fa-user-plus" style="font-size: 2rem; color: #CBD5E1;"></i>
                                <p class="mt-2 mb-0 small fw-semibold">Aucune attribution pour ce niveau</p>
                            </div>
                            <?php endif; ?>
                        </div>
                    </div>

                    <!-- Classes sans enseignant -->
                    <?php if(count($classes_sans_ens_niveau) > 0): ?>
                    <div class="card border-0 rounded-4 shadow-sm mb-4"
                         style="border-left: 4px solid #F59E0B !important;">
                        <div class="card-body p-4">
                            <h6 class="fw-bold mb-3" style="color: #92400E;">
                                <i class="fas fa-exclamation-triangle me-2" style="color: #F59E0B;"></i>
                                Classes sans enseignant - <?= htmlspecialchars($niveau_libelle) ?>
                            </h6>
                            <div class="row g-2">
                                <?php foreach($classes_sans_ens_niveau as $classe): ?>
                                <div class="col-md-3 col-6">
                                    <div class="p-3 rounded-3 text-center" style="background: #FEF3C7;">
                                        <i class="fas fa-school" style="color: #F59E0B; font-size: 1.3rem;"></i>
                                        <p class="fw-bold mb-0 mt-1" style="color: #92400E; font-size: 0.9rem;">
                                            <?= htmlspecialchars($classe['libelle']) ?>
                                        </p>
                                        <small style="color: #B45309;">
                                            <?= (int)$classe['manque_enseignants'] ?> <?= !empty($classe['est_creche_prescolaire']) ? 'compétence(s)' : 'matière(s)' ?> sans enseignant
                                        </small>
                                    </div>
                                </div>
                                <?php endforeach; ?>
                            </div>
                        </div>
                    </div>
                    <?php endif; ?>
                </div>
                <?php 
                    $first = false;
                endforeach; 
                ?>
            </div>

            <!-- ===== DERNIÈRES NOTES (barème dynamique) ===== -->
            <div class="card border-0 rounded-4 shadow-sm mb-4">
                <div class="card-body p-4">
                    <h6 class="fw-bold mb-3" style="color: #0A2540;">
                        <i class="fas fa-clipboard-list me-2" style="color: #D4AF37;"></i>
                        Dernières notes saisies
                    </h6>

                    <?php if(count($dernieres_notes) > 0): ?>
                    <div class="table-responsive">
                        <table class="table table-hover align-middle mb-0">
                            <thead>
                                <tr>
                                    <th style="background: #0A2540; color: white; font-size: 0.7rem; text-transform: uppercase; padding: 12px 15px; border: none;">Élève</th>
                                    <th style="background: #0A2540; color: white; font-size: 0.7rem; text-transform: uppercase; padding: 12px 15px; border: none;">Matricule</th>
                                    <th style="background: #0A2540; color: white; font-size: 0.7rem; text-transform: uppercase; padding: 12px 15px; border: none;">Matière</th>
                                    <th style="background: #0A2540; color: white; font-size: 0.7rem; text-transform: uppercase; padding: 12px 15px; border: none;">Évaluation</th>
                                    <th style="background: #0A2540; color: white; font-size: 0.7rem; text-transform: uppercase; padding: 12px 15px; border: none;">Note</th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php foreach($dernieres_notes as $note):
                                    // Barème dynamique : si note_sur absent ou 0 -> fallback sur 20
                                    $note_sur = (float)($note['note_sur'] ?? 0);
                                    if ($note_sur <= 0) { $note_sur = 20; }
                                    $note_val = (float)$note['note'];
                                    $seuil = $note_sur / 2;
                                    $est_bonne = ($note_val >= $seuil);
                                    // Affichage propre du barème (20, 10, 30…)
                                    $note_sur_affiche = rtrim(rtrim(number_format($note_sur, 2, '.', ''), '0'), '.');
                                ?>
                                <tr>
                                    <td><strong style="color: #0A2540;"><?= htmlspecialchars($note['prenom'] . ' ' . $note['nom']) ?></strong></td>
                                    <td class="text-secondary small"><?= htmlspecialchars($note['matricule']) ?></td>
                                    <td><?= htmlspecialchars($note['matiere']) ?></td>
                                    <td class="text-secondary small"><?= htmlspecialchars($note['evaluation_libelle'] ?? '') ?></td>
                                    <td>
                                        <span class="badge rounded-pill fw-semibold"
                                              style="background: <?= $est_bonne ? '#DCFCE7' : '#FEE2E2' ?>; 
                                                     color: <?= $est_bonne ? '#166534' : '#991B1B' ?>; 
                                                     font-size: 0.7rem; padding: 5px 12px;">
                                            <?= htmlspecialchars(rtrim(rtrim(number_format($note_val, 2, '.', ''), '0'), '.')) ?>/<?= htmlspecialchars($note_sur_affiche) ?>
                                        </span>
                                    </td>
                                </tr>
                                <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>
                    <?php else: ?>
                    <div class="text-center py-4 text-secondary">
                        <i class="fas fa-clipboard-list" style="font-size: 2rem; color: #CBD5E1;"></i>
                        <p class="mt-2 mb-0 small fw-semibold">Aucune note saisie pour le moment</p>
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

<!-- ===== BOOTSTRAP JS ===== -->
<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/js/bootstrap.bundle.min.js"></script>

<script>
// ===== PERSISTANCE DE L'ONGLET ACTIF =====
document.querySelectorAll('button[data-bs-toggle="tab"]').forEach(tab => {
    tab.addEventListener('shown.bs.tab', function(e) {
        sessionStorage.setItem('activeTabDirecteur', this.id);
    });
});

const activeTabId = sessionStorage.getItem('activeTabDirecteur');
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