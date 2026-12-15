<?php
// conception_emploi.php - Conception interactive de l'emploi du temps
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
$est_directeur = false;
$est_responsable = false;
$cycle_responsable = null;

$roles_autorises = ['DIRECTEUR_ETUDES', 'PROMOTEUR', 'DG', 'DGA', 'RESPONSABLE_PEDAGOGIQUE'];

if($type_utilisateur == 'utilisateur') {
    $stmt = $pdo->prepare("SELECT r.nom_role FROM utilisateurs u JOIN roles r ON u.id_role = r.id_role WHERE u.id_utilisateur = ? AND u.actif = 1");
    $stmt->execute([$user_id]);
    $role = $stmt->fetch();
    if($role && in_array($role['nom_role'], $roles_autorises)) {
        $acces_autorise = true;
        $role_nom = $role['nom_role'];
        $_SESSION['role_nom'] = $role_nom;
        if($role_nom == 'RESPONSABLE_PEDAGOGIQUE') {
            $est_responsable = true;
        } elseif($role_nom == 'DIRECTEUR_ETUDES') {
            $est_directeur = true;
        }
    }
} elseif($type_utilisateur == 'personnel') {
    $stmt = $pdo->prepare("SELECT p.*, r.nom_role FROM personnel_administratif p LEFT JOIN roles r ON p.id_role = r.id_role WHERE p.id_personnel = ? AND p.actif = 1");
    $stmt->execute([$user_id]);
    $personnel = $stmt->fetch();
    if($personnel && in_array($personnel['nom_role'], $roles_autorises)) {
        $acces_autorise = true;
        $role_nom = $personnel['nom_role'];
        $_SESSION['nom'] = $personnel['nom'];
        $_SESSION['prenom'] = $personnel['prenom'];
        $_SESSION['role_nom'] = $personnel['nom_role'];
        if($role_nom == 'RESPONSABLE_PEDAGOGIQUE') {
            $est_responsable = true;
            $cycle_responsable = $personnel['cycle'] ?? '';
        } elseif($role_nom == 'DIRECTEUR_ETUDES') {
            $est_directeur = true;
        }
    }
}

if(!$acces_autorise && isset($_SESSION['role_nom'])) {
    $role_nom = $_SESSION['role_nom'];
    if(in_array($role_nom, $roles_autorises)) {
        $acces_autorise = true;
        if($role_nom == 'RESPONSABLE_PEDAGOGIQUE') {
            $est_responsable = true;
        } elseif($role_nom == 'DIRECTEUR_ETUDES') {
            $est_directeur = true;
        }
    }
}

if(!$acces_autorise) {
    header('Location: acces_refuse.php');
    exit;
}

// ===== RÉCUPÉRER L'ANNÉE SCOLAIRE ACTIVE =====
$stmt = $pdo->query("SELECT * FROM annees_scolaires WHERE active = 1");
$annee_active = $stmt->fetch();
$id_annee_active = $annee_active['id_annee'] ?? 0;
$peut_concevoir = $est_responsable || $est_directeur;

// ===== HELPERS =====
function statuts_editables(): array {
    return ['BROUILLON', 'REJETE_DIRECTEUR', 'ENVOYE_ENSEIGNANTS'];
}

function peut_etre_edite(?array $emploi, bool $peut_concevoir): bool {
    if (!$emploi || !$peut_concevoir) return false;
    return in_array($emploi['statut'], statuts_editables(), true)
        && (int)$emploi['est_actif'] === 1;
}

function verifier_acces_edition(PDO $pdo, int $id_emploi, bool $peut_concevoir): array {
    if (!$peut_concevoir) {
        throw new Exception('Action réservée au Responsable pédagogique ou au Directeur des Études.');
    }
    $stmt = $pdo->prepare("SELECT id_emploi, statut, est_actif, version, id_classe FROM emplois_temps WHERE id_emploi = ?");
    $stmt->execute([$id_emploi]);
    $emploi = $stmt->fetch();
    if (!$emploi) {
        throw new Exception('Emploi du temps introuvable.');
    }
    if (!in_array($emploi['statut'], statuts_editables(), true)) {
        throw new Exception('Cet emploi du temps ne peut plus être modifié (statut : ' . $emploi['statut'] . ').');
    }
    if ((int)$emploi['est_actif'] !== 1) {
        throw new Exception('Cet emploi du temps est archivé.');
    }
    return $emploi;
}

// ===== TRAITEMENT AJAX =====
$is_ajax = isset($_SERVER['HTTP_X_REQUESTED_WITH']) && strtolower($_SERVER['HTTP_X_REQUESTED_WITH']) == 'xmlhttprequest';

if($is_ajax) {
    ini_set('display_errors', '0');
    error_reporting(E_ALL);
    set_error_handler(function($errno, $errstr, $errfile, $errline) {
        throw new ErrorException($errstr, 0, $errno, $errfile, $errline);
    });

    header('Content-Type: application/json; charset=utf-8');
    $response = ['success' => false, 'message' => '', 'data' => null];

    try {
        if(!isset($_POST['action'])) {
            throw new Exception('Action non spécifiée.');
        }

        $action = $_POST['action'];
        $actions_conception = [
            'sauvegarder_creneau', 'supprimer_cours', 'ajouter_pause',
            'supprimer_creneau', 'ajouter_creneau', 'ajouter_jour',
            'supprimer_jour', 'initialiser_emploi', 'envoyer_enseignants',
            'creer_version'
        ];
        $actions_responsable = ['envoyer_directeur', 'archiver_emploi', 'reactiver_emploi'];

        if(in_array($action, $actions_conception, true) && !$peut_concevoir) {
            throw new Exception('Cette action est réservée au Responsable pédagogique ou au Directeur des Études.');
        }

        if(in_array($action, $actions_responsable, true) && !$est_responsable) {
            throw new Exception('Cette action est réservée au Responsable pédagogique.');
        }

        if(in_array($action, ['valider_directeur', 'rejeter_directeur'], true) && !$est_directeur) {
            throw new Exception('Cette action est réservée au Directeur des études.');
        }

        // ===== VÉRIFICATION CENTRALISÉE DE L'ÉDITION =====
        $actions_edition = [
            'sauvegarder_creneau', 'supprimer_cours', 'ajouter_pause',
            'supprimer_creneau', 'ajouter_creneau', 'ajouter_jour',
            'supprimer_jour'
        ];

        if (in_array($action, $actions_edition, true)) {
            $id_emploi_concerne = 0;
            if (!empty($_POST['id_emploi'])) {
                $id_emploi_concerne = (int)$_POST['id_emploi'];
            } elseif (!empty($_POST['id_creneau'])) {
                $stmt = $pdo->prepare("
                    SELECT et.id_emploi
                    FROM emplois_temps_creneaux c
                    JOIN emplois_temps_jours j ON c.id_jour = j.id_jour
                    JOIN emplois_temps et ON j.id_emploi = et.id_emploi
                    WHERE c.id_creneau = ?
                ");
                $stmt->execute([(int)$_POST['id_creneau']]);
                $id_emploi_concerne = (int)$stmt->fetchColumn();
            } elseif (!empty($_POST['id_jour'])) {
                $stmt = $pdo->prepare("
                    SELECT et.id_emploi
                    FROM emplois_temps_jours j
                    JOIN emplois_temps et ON j.id_emploi = et.id_emploi
                    WHERE j.id_jour = ?
                ");
                $stmt->execute([(int)$_POST['id_jour']]);
                $id_emploi_concerne = (int)$stmt->fetchColumn();
            }

            if ($id_emploi_concerne <= 0) {
                throw new Exception('Impossible de déterminer l\'emploi concerné. Vérifiez que l\'emploi est bien chargé.');
            }
            verifier_acces_edition($pdo, $id_emploi_concerne, $peut_concevoir);
        }

        switch($action) {

            // ============================================================
            // SAUVEGARDER UN COURS
            // ============================================================
            case 'sauvegarder_creneau':
                $id_creneau = (int)($_POST['id_creneau'] ?? 0);
                $id_matiere = (int)($_POST['id_matiere'] ?? 0);
                $salle = trim($_POST['salle'] ?? '');

                if($id_creneau <= 0) {
                    throw new Exception('Identifiant du créneau manquant.');
                }
                if($id_matiere <= 0) {
                    throw new Exception('Veuillez sélectionner une matière.');
                }

                $stmt = $pdo->prepare("
                    SELECT et.id_emploi, et.id_classe, c.id_jour
                    FROM emplois_temps_creneaux c
                    JOIN emplois_temps_jours j ON c.id_jour = j.id_jour
                    JOIN emplois_temps et ON j.id_emploi = et.id_emploi
                    WHERE c.id_creneau = ?
                ");
                $stmt->execute([$id_creneau]);
                $contexte = $stmt->fetch();

                if(!$contexte) {
                    throw new Exception('Créneau introuvable ou emploi du temps non associé.');
                }

                $id_classe_contexte = (int)$contexte['id_classe'];

                $stmt = $pdo->prepare("
                    SELECT id_enseignant
                    FROM matieres_classes
                    WHERE id_matiere = ? AND id_classe = ?
                    LIMIT 1
                ");
                $stmt->execute([$id_matiere, $id_classe_contexte]);
                $lien = $stmt->fetch();

                if(!$lien) {
                    throw new Exception('Cette matière n\'est pas associée à la classe de cet emploi du temps.');
                }

                $id_enseignant = (int)$lien['id_enseignant'];

                if($id_enseignant <= 0) {
                    throw new Exception('Aucun enseignant valide associé à cette matière pour cette classe.');
                }

                $stmt = $pdo->prepare("SELECT id_enseignant FROM enseignants WHERE id_enseignant = ? AND actif = 1");
                $stmt->execute([$id_enseignant]);
                if(!$stmt->fetch()) {
                    throw new Exception('L\'enseignant associé à cette matière est inactif ou introuvable.');
                }

                $stmt = $pdo->prepare("SELECT id_cours FROM emplois_temps_cours WHERE id_creneau = ?");
                $stmt->execute([$id_creneau]);
                $existant = $stmt->fetch();

                if($existant) {
                    $stmt = $pdo->prepare("
                        UPDATE emplois_temps_cours
                        SET id_matiere = ?, id_enseignant = ?, salle = ?
                        WHERE id_creneau = ?
                    ");
                    $stmt->execute([$id_matiere, $id_enseignant, $salle, $id_creneau]);
                } else {
                    $stmt = $pdo->prepare("
                        INSERT INTO emplois_temps_cours (id_creneau, id_matiere, id_enseignant, salle)
                        VALUES (?, ?, ?, ?)
                    ");
                    $stmt->execute([$id_creneau, $id_matiere, $id_enseignant, $salle]);
                }

                $response['success'] = true;
                $response['message'] = 'Cours enregistré avec succès.';
                break;

            // ============================================================
            // SUPPRIMER UN COURS
            // ============================================================
            case 'supprimer_cours':
                $id_creneau = (int)($_POST['id_creneau'] ?? 0);
                if($id_creneau <= 0) throw new Exception('Identifiant du créneau manquant.');
                $stmt = $pdo->prepare("DELETE FROM emplois_temps_cours WHERE id_creneau = ?");
                $stmt->execute([$id_creneau]);
                $response['success'] = true;
                $response['message'] = 'Cours supprimé.';
                break;

            // ============================================================
            // AJOUTER UNE PAUSE
            // ============================================================
            case 'ajouter_pause':
                $id_jour = (int)($_POST['id_jour'] ?? 0);
                $heure_debut = $_POST['heure_debut'] ?? '';
                $heure_fin = $_POST['heure_fin'] ?? '';
                $libelle = trim($_POST['libelle'] ?? 'Pause');

                if($id_jour <= 0) throw new Exception('Jour manquant.');
                if(!preg_match('/^\d{2}:\d{2}/', $heure_debut)) throw new Exception('Heure de début invalide.');
                if(!preg_match('/^\d{2}:\d{2}/', $heure_fin)) throw new Exception('Heure de fin invalide.');

                $stmt = $pdo->prepare("SELECT MAX(ordre) as max_ordre FROM emplois_temps_creneaux WHERE id_jour = ?");
                $stmt->execute([$id_jour]);
                $max_ordre = (int)($stmt->fetch()['max_ordre'] ?? 0);

                $stmt = $pdo->prepare("
                    INSERT INTO emplois_temps_creneaux (id_jour, heure_debut, heure_fin, ordre, est_pause, libelle_pause)
                    VALUES (?, ?, ?, ?, 1, ?)
                ");
                $stmt->execute([$id_jour, $heure_debut, $heure_fin, $max_ordre + 1, $libelle]);

                $response['success'] = true;
                $response['message'] = 'Pause ajoutée.';
                break;

            // ============================================================
            // SUPPRIMER UN CRÉNEAU
            // ============================================================
            case 'supprimer_creneau':
                $id_creneau = (int)($_POST['id_creneau'] ?? 0);
                if($id_creneau <= 0) throw new Exception('Identifiant du créneau manquant.');
                $stmt = $pdo->prepare("DELETE FROM emplois_temps_cours WHERE id_creneau = ?");
                $stmt->execute([$id_creneau]);
                $stmt = $pdo->prepare("DELETE FROM emplois_temps_creneaux WHERE id_creneau = ?");
                $stmt->execute([$id_creneau]);
                $response['success'] = true;
                $response['message'] = 'Créneau supprimé.';
                break;

            // ============================================================
            // AJOUTER UN CRÉNEAU
            // ============================================================
            case 'ajouter_creneau':
                $id_jour = (int)($_POST['id_jour'] ?? 0);
                $heure_debut = $_POST['heure_debut'] ?? '';
                $heure_fin = $_POST['heure_fin'] ?? '';

                if($id_jour <= 0) throw new Exception('Jour manquant.');
                if(!preg_match('/^\d{2}:\d{2}/', $heure_debut)) throw new Exception('Heure de début invalide.');
                if(!preg_match('/^\d{2}:\d{2}/', $heure_fin)) throw new Exception('Heure de fin invalide.');

                $stmt = $pdo->prepare("SELECT MAX(ordre) as max_ordre FROM emplois_temps_creneaux WHERE id_jour = ?");
                $stmt->execute([$id_jour]);
                $max_ordre = (int)($stmt->fetch()['max_ordre'] ?? 0);

                $stmt = $pdo->prepare("
                    INSERT INTO emplois_temps_creneaux (id_jour, heure_debut, heure_fin, ordre, est_pause)
                    VALUES (?, ?, ?, ?, 0)
                ");
                $stmt->execute([$id_jour, $heure_debut, $heure_fin, $max_ordre + 1]);

                $response['success'] = true;
                $response['message'] = 'Créneau ajouté.';
                break;

            // ============================================================
            // AJOUTER UN JOUR
            // ============================================================
            case 'ajouter_jour':
                $id_emploi = (int)($_POST['id_emploi'] ?? 0);
                $jour_semaine = strtoupper(trim($_POST['jour_semaine'] ?? ''));

                if($id_emploi <= 0) throw new Exception('Emploi manquant.');
                if(empty($jour_semaine)) throw new Exception('Jour de la semaine manquant.');

                $jours_valides = ['LUNDI', 'MARDI', 'MERCREDI', 'JEUDI', 'VENDREDI', 'SAMEDI'];
                if(!in_array($jour_semaine, $jours_valides, true)) {
                    throw new Exception('Jour de la semaine invalide.');
                }

                $stmt = $pdo->prepare("SELECT id_jour FROM emplois_temps_jours WHERE id_emploi = ? AND UPPER(TRIM(jour_semaine)) = ?");
                $stmt->execute([$id_emploi, $jour_semaine]);
                if($stmt->fetch()) {
                    throw new Exception('Ce jour existe déjà.');
                }

                $stmt = $pdo->prepare("SELECT MAX(ordre) as max_ordre FROM emplois_temps_jours WHERE id_emploi = ?");
                $stmt->execute([$id_emploi]);
                $max_ordre = (int)($stmt->fetch()['max_ordre'] ?? 0);

                $stmt = $pdo->prepare("
                    INSERT INTO emplois_temps_jours (id_emploi, jour_semaine, ordre)
                    VALUES (?, ?, ?)
                ");
                $stmt->execute([$id_emploi, $jour_semaine, $max_ordre + 1]);

                $new_id_jour = (int)$pdo->lastInsertId();

                $response['success'] = true;
                $response['data'] = ['id_jour' => $new_id_jour, 'jour_semaine' => $jour_semaine];
                $response['message'] = 'Jour ' . $jour_semaine . ' ajouté.';
                break;

            // ============================================================
            // SUPPRIMER UN JOUR
            // ============================================================
            case 'supprimer_jour':
                $id_jour = (int)($_POST['id_jour'] ?? 0);
                if($id_jour <= 0) throw new Exception('Identifiant du jour manquant.');

                $stmt = $pdo->prepare("SELECT id_creneau FROM emplois_temps_creneaux WHERE id_jour = ?");
                $stmt->execute([$id_jour]);
                $creneaux = $stmt->fetchAll();
                foreach($creneaux as $c) {
                    $stmt = $pdo->prepare("DELETE FROM emplois_temps_cours WHERE id_creneau = ?");
                    $stmt->execute([$c['id_creneau']]);
                }
                $stmt = $pdo->prepare("DELETE FROM emplois_temps_creneaux WHERE id_jour = ?");
                $stmt->execute([$id_jour]);
                $stmt = $pdo->prepare("DELETE FROM emplois_temps_jours WHERE id_jour = ?");
                $stmt->execute([$id_jour]);

                $response['success'] = true;
                $response['message'] = 'Jour supprimé.';
                break;

            // ============================================================
            // INITIALISER UN EMPLOI
            // ============================================================
            case 'initialiser_emploi':
                $id_classe = (int)($_POST['id_classe'] ?? 0);
                if($id_classe <= 0) throw new Exception('Classe manquante.');

                $stmt = $pdo->prepare("
                    SELECT id_emploi FROM emplois_temps
                    WHERE id_classe = ? AND id_annee = ? AND est_actif = 1
                    LIMIT 1
                ");
                $stmt->execute([$id_classe, $id_annee_active]);
                $existant = $stmt->fetch();

                if($existant) {
                    $response['data'] = ['id_emploi' => $existant['id_emploi']];
                    $response['success'] = true;
                    $response['message'] = 'Un emploi du temps existe déjà.';
                    break;
                }

                $titre = "Emploi du temps - Classe " . $id_classe;
                $stmt = $pdo->prepare("
                    INSERT INTO emplois_temps (id_classe, id_annee, titre, version, statut, est_actif, cree_par, date_creation)
                    VALUES (?, ?, ?, 1, 'BROUILLON', 1, ?, NOW())
                ");
                $stmt->execute([$id_classe, $id_annee_active, $titre, $user_id]);
                $id_emploi = $pdo->lastInsertId();

                $stmt = $pdo->prepare("
                    INSERT INTO emplois_temps_historique (id_emploi, id_personnel, action, details, date_action)
                    VALUES (?, ?, 'CREATION', 'Emploi du temps initialisé', NOW())
                ");
                $stmt->execute([$id_emploi, $user_id]);

                $response['success'] = true;
                $response['data'] = ['id_emploi' => $id_emploi];
                $response['message'] = 'Emploi du temps initialisé.';
                break;

            // ============================================================
            // ENVOYER AU DIRECTEUR
            // ============================================================
            case 'envoyer_directeur':
                $id_emploi = (int)($_POST['id_emploi'] ?? 0);
                if($id_emploi <= 0) throw new Exception('Emploi manquant.');

                $emploi_verif = verifier_acces_edition($pdo, $id_emploi, $est_responsable);
                $etait_diffuse = ($emploi_verif['statut'] === 'ENVOYE_ENSEIGNANTS');

                $stmt = $pdo->prepare("
                    UPDATE emplois_temps
                    SET statut = 'ENVOYE_DIRECTEUR',
                        date_envoi_directeur = NOW(),
                        envoye_par_responsable = ?,
                        date_validation_directeur = NULL,
                        valide_par_directeur = NULL,
                        date_rejet_directeur = NULL,
                        rejete_par_directeur = NULL,
                        motif_rejet = NULL,
                        date_envoi_enseignants = NULL,
                        envoye_par_responsable_enseignants = NULL
                    WHERE id_emploi = ? AND est_actif = 1
                ");
                $stmt->execute([$user_id, $id_emploi]);

                if($stmt->rowCount() === 0) {
                    throw new Exception('Impossible d\'envoyer cet emploi du temps.');
                }

                $directeur_id = null;
                $directeur_nom = '';

                $stmt = $pdo->prepare("
                    SELECT p.id_personnel as id_utilisateur, p.nom, p.prenom
                    FROM personnel_administratif p
                    JOIN roles r ON p.id_role = r.id_role
                    WHERE r.nom_role = 'DIRECTEUR_ETUDES' AND p.actif = 1
                    LIMIT 1
                ");
                $stmt->execute();
                $directeur = $stmt->fetch();
                if($directeur) {
                    $directeur_id = $directeur['id_utilisateur'];
                    $directeur_nom = $directeur['prenom'] . ' ' . $directeur['nom'];
                }

                if(!$directeur_id) {
                    $stmt = $pdo->prepare("
                        SELECT u.id_utilisateur, u.nom, u.prenom
                        FROM utilisateurs u
                        JOIN roles r ON u.id_role = r.id_role
                        WHERE r.nom_role = 'DIRECTEUR_ETUDES' AND u.actif = 1
                        LIMIT 1
                    ");
                    $stmt->execute();
                    $directeur = $stmt->fetch();
                    if($directeur) {
                        $directeur_id = $directeur['id_utilisateur'];
                        $directeur_nom = $directeur['prenom'] . ' ' . $directeur['nom'];
                    }
                }

                if($directeur_id) {
                    $stmt = $pdo->prepare("
                        INSERT INTO emplois_temps_notifications (id_emploi, id_destinataire, type_destinataire, date_envoi)
                        VALUES (?, ?, 'directeur', NOW())
                    ");
                    $stmt->execute([$id_emploi, $directeur_id]);

                    $stmt = $pdo->prepare("
                        SELECT c.libelle as classe_libelle
                        FROM emplois_temps et
                        JOIN classes c ON et.id_classe = c.id_classe
                        WHERE et.id_emploi = ?
                    ");
                    $stmt->execute([$id_emploi]);
                    $classe = $stmt->fetch();

                    $prefixe = $etait_diffuse
                        ? "🔄 <strong>Mise à jour</strong> d'un emploi du temps déjà diffusé"
                        : "Un emploi du temps est en attente de votre validation.";
                    $message_contenu = $prefixe . "<br><br>";
                    $message_contenu .= "Classe: " . htmlspecialchars($classe['classe_libelle'] ?? '') . "<br>";
                    $message_contenu .= "Envoyé par: " . htmlspecialchars(($_SESSION['prenom'] ?? '') . ' ' . ($_SESSION['nom'] ?? '')) . "<br>";
                    $message_contenu .= "Date: " . date('d/m/Y H:i') . "<br><br>";
                    $message_contenu .= "Veuillez vous connecter pour valider ou rejeter cet emploi du temps.";

                    $stmt = $pdo->prepare("
                        INSERT INTO messages (id_parent, id_destinataire, sujet, contenu, date_envoi, lu, type_expediteur, type_destinataire)
                        VALUES (?, ?, ?, ?, NOW(), 0, 'utilisateur', 'personnel')
                    ");
                    $stmt->execute([
                        $user_id,
                        $directeur_id,
                        "📅 Emploi du temps en attente de validation",
                        $message_contenu
                    ]);
                }

                $details_histo = $etait_diffuse
                    ? 'Renvoi au Directeur après modification d\'un emploi déjà diffusé aux enseignants'
                    : 'Emploi du temps envoyé au Directeur des Études';

                $stmt = $pdo->prepare("
                    INSERT INTO emplois_temps_historique (id_emploi, id_personnel, action, details, date_action)
                    VALUES (?, ?, 'ENVOI_DIRECTEUR', ?, NOW())
                ");
                $stmt->execute([$id_emploi, $user_id, $details_histo]);

                $response['success'] = true;
                $response['message'] = $etait_diffuse
                    ? 'Emploi du temps renvoyé au Directeur des Études. La diffusion précédente est annulée jusqu\'à nouvelle validation.'
                    : 'Emploi du temps envoyé au Directeur des Études pour validation.';
                break;

            // ============================================================
            // VALIDER PAR LE DIRECTEUR
            // ============================================================
            case 'valider_directeur':
                $id_emploi = (int)($_POST['id_emploi'] ?? 0);
                if($id_emploi <= 0) throw new Exception('Emploi manquant.');

                $stmt = $pdo->prepare("
                    SELECT r.nom_role
                    FROM personnel_administratif p
                    JOIN roles r ON p.id_role = r.id_role
                    WHERE p.id_personnel = ? AND p.actif = 1
                ");
                $stmt->execute([$user_id]);
                $role_check = $stmt->fetch();

                if(!$role_check) {
                    $stmt = $pdo->prepare("
                        SELECT r.nom_role
                        FROM utilisateurs u
                        JOIN roles r ON u.id_role = r.id_role
                        WHERE u.id_utilisateur = ? AND u.actif = 1
                    ");
                    $stmt->execute([$user_id]);
                    $role_check = $stmt->fetch();
                }

                if(!$role_check || $role_check['nom_role'] != 'DIRECTEUR_ETUDES') {
                    throw new Exception('Seul le Directeur des Études peut valider un emploi du temps.');
                }

                $stmt = $pdo->prepare("
                    UPDATE emplois_temps
                    SET statut = 'VALIDE_DIRECTEUR', date_validation_directeur = NOW(), valide_par_directeur = ?
                    WHERE id_emploi = ? AND statut IN ('ENVOYE_DIRECTEUR', 'BROUILLON', 'REJETE_DIRECTEUR') AND est_actif = 1
                ");
                $stmt->execute([$user_id, $id_emploi]);

                if($stmt->rowCount() === 0) {
                    throw new Exception('Cet emploi du temps n\'est pas en attente de validation.');
                }

                $stmt = $pdo->prepare("SELECT cree_par FROM emplois_temps WHERE id_emploi = ?");
                $stmt->execute([$id_emploi]);
                $responsable = $stmt->fetch();

                if($responsable && (int)$responsable['cree_par'] !== (int)$user_id) {
                    $stmt = $pdo->prepare("
                        INSERT INTO emplois_temps_notifications (id_emploi, id_destinataire, type_destinataire, date_envoi)
                        VALUES (?, ?, 'responsable', NOW())
                    ");
                    $stmt->execute([$id_emploi, $responsable['cree_par']]);

                    $message_contenu = "Votre emploi du temps a été validé par le Directeur des Études.<br><br>";
                    $message_contenu .= "Vous pouvez maintenant le diffuser aux enseignants.";

                    $stmt = $pdo->prepare("
                        INSERT INTO messages (id_parent, id_destinataire, sujet, contenu, date_envoi, lu, type_expediteur, type_destinataire)
                        VALUES (?, ?, ?, ?, NOW(), 0, 'personnel', 'personnel')
                    ");
                    $stmt->execute([
                        $user_id,
                        $responsable['cree_par'],
                        "✅ Emploi du temps validé",
                        $message_contenu
                    ]);
                }

                $stmt = $pdo->prepare("
                    INSERT INTO emplois_temps_historique (id_emploi, id_personnel, action, details, date_action)
                    VALUES (?, ?, 'VALIDATION', 'Emploi du temps validé par le Directeur des Études', NOW())
                ");
                $stmt->execute([$id_emploi, $user_id]);

                $response['success'] = true;
                $response['message'] = 'Emploi du temps validé avec succès.';
                break;

            // ============================================================
            // REJETER PAR LE DIRECTEUR
            // ============================================================
            case 'rejeter_directeur':
                $id_emploi = (int)($_POST['id_emploi'] ?? 0);
                $motif_rejet = trim($_POST['motif_rejet'] ?? '');

                if($id_emploi <= 0) throw new Exception('Emploi manquant.');
                if(empty($motif_rejet)) throw new Exception('Motif de rejet requis.');

                $stmt = $pdo->prepare("
                    SELECT r.nom_role
                    FROM personnel_administratif p
                    JOIN roles r ON p.id_role = r.id_role
                    WHERE p.id_personnel = ? AND p.actif = 1
                ");
                $stmt->execute([$user_id]);
                $role_check = $stmt->fetch();

                if(!$role_check) {
                    $stmt = $pdo->prepare("
                        SELECT r.nom_role
                        FROM utilisateurs u
                        JOIN roles r ON u.id_role = r.id_role
                        WHERE u.id_utilisateur = ? AND u.actif = 1
                    ");
                    $stmt->execute([$user_id]);
                    $role_check = $stmt->fetch();
                }

                if(!$role_check || $role_check['nom_role'] != 'DIRECTEUR_ETUDES') {
                    throw new Exception('Seul le Directeur des Études peut rejeter un emploi du temps.');
                }

                $stmt = $pdo->prepare("
                    UPDATE emplois_temps
                    SET statut = 'REJETE_DIRECTEUR', date_rejet_directeur = NOW(), rejete_par_directeur = ?, motif_rejet = ?
                    WHERE id_emploi = ? AND statut = 'ENVOYE_DIRECTEUR' AND est_actif = 1
                ");
                $stmt->execute([$user_id, $motif_rejet, $id_emploi]);

                if($stmt->rowCount() === 0) {
                    throw new Exception('Cet emploi du temps n\'est pas en attente de validation.');
                }

                $stmt = $pdo->prepare("SELECT cree_par FROM emplois_temps WHERE id_emploi = ?");
                $stmt->execute([$id_emploi]);
                $responsable = $stmt->fetch();

                if($responsable) {
                    $stmt = $pdo->prepare("
                        INSERT INTO emplois_temps_notifications (id_emploi, id_destinataire, type_destinataire, date_envoi)
                        VALUES (?, ?, 'responsable', NOW())
                    ");
                    $stmt->execute([$id_emploi, $responsable['cree_par']]);

                    $message_contenu = "Votre emploi du temps a été rejeté par le Directeur des Études.<br><br>";
                    $message_contenu .= "Motif: " . htmlspecialchars($motif_rejet) . "<br><br>";
                    $message_contenu .= "Veuillez corriger les points mentionnés et le soumettre à nouveau.";

                    $stmt = $pdo->prepare("
                        INSERT INTO messages (id_parent, id_destinataire, sujet, contenu, date_envoi, lu, type_expediteur, type_destinataire)
                        VALUES (?, ?, ?, ?, NOW(), 0, 'personnel', 'personnel')
                    ");
                    $stmt->execute([
                        $user_id,
                        $responsable['cree_par'],
                        "❌ Emploi du temps rejeté",
                        $message_contenu
                    ]);
                }

                $stmt = $pdo->prepare("
                    INSERT INTO emplois_temps_historique (id_emploi, id_personnel, action, details, date_action)
                    VALUES (?, ?, 'REJET', 'Emploi du temps rejeté par le Directeur des Études', NOW())
                ");
                $stmt->execute([$id_emploi, $user_id]);

                $response['success'] = true;
                $response['message'] = 'Emploi du temps rejeté.';
                break;

            // ============================================================
            // ENVOYER AUX ENSEIGNANTS
            // ============================================================
            case 'envoyer_enseignants':
                $id_emploi = (int)($_POST['id_emploi'] ?? 0);
                if($id_emploi <= 0) throw new Exception('Emploi manquant.');

                $stmt = $pdo->prepare("SELECT statut, id_classe FROM emplois_temps WHERE id_emploi = ?");
                $stmt->execute([$id_emploi]);
                $emploi = $stmt->fetch();

                if(!$emploi || $emploi['statut'] != 'VALIDE_DIRECTEUR') {
                    throw new Exception('L\'emploi doit être validé par le Directeur des Études.');
                }

                $id_classe_emploi = (int)$emploi['id_classe'];

                $stmt = $pdo->prepare("
                    SELECT DISTINCT e.id_enseignant, e.nom, e.prenom,
                           (SELECT u.id_utilisateur FROM utilisateurs u
                            WHERE u.id_enseignant = e.id_enseignant AND u.actif = 1 LIMIT 1) AS id_utilisateur
                    FROM enseignants e
                    JOIN matieres_classes mc ON e.id_enseignant = mc.id_enseignant
                    WHERE mc.id_classe = ? AND e.actif = 1
                ");
                $stmt->execute([$id_classe_emploi]);
                $enseignants = $stmt->fetchAll();

                if(empty($enseignants)) {
                    throw new Exception('Aucun enseignant trouvé pour cette classe.');
                }

                $stmt = $pdo->prepare("
                    UPDATE emplois_temps
                    SET statut = 'ENVOYE_ENSEIGNANTS', date_envoi_enseignants = NOW(), envoye_par_responsable_enseignants = ?
                    WHERE id_emploi = ?
                ");
                $stmt->execute([$user_id, $id_emploi]);

                $stmt = $pdo->prepare("
                    SELECT c.libelle as classe_libelle
                    FROM emplois_temps et
                    JOIN classes c ON et.id_classe = c.id_classe
                    WHERE et.id_emploi = ?
                ");
                $stmt->execute([$id_emploi]);
                $classe = $stmt->fetch();
                $classe_libelle = $classe['classe_libelle'] ?? '';

                $nb_enseignants = 0;
                $nb_messages = 0;

                foreach($enseignants as $ens) {
                    $stmt = $pdo->prepare("
                        INSERT INTO emplois_temps_notifications (id_emploi, id_destinataire, type_destinataire, date_envoi)
                        VALUES (?, ?, 'enseignant', NOW())
                    ");
                    $stmt->execute([$id_emploi, $ens['id_enseignant']]);
                    $nb_enseignants++;

                    if(!empty($ens['id_utilisateur'])) {
                        $message_contenu = "Un nouvel emploi du temps est disponible pour votre classe.<br><br>";
                        $message_contenu .= "Classe: " . htmlspecialchars($classe_libelle) . "<br>";
                        $message_contenu .= "Année scolaire: " . htmlspecialchars($annee_active['libelle'] ?? '') . "<br><br>";
                        $message_contenu .= "Connectez-vous pour le consulter.";

                        $stmt = $pdo->prepare("
                            INSERT INTO messages (id_parent, id_destinataire, sujet, contenu, date_envoi, lu, type_expediteur, type_destinataire)
                            VALUES (?, ?, ?, ?, NOW(), 0, 'personnel', 'enseignant')
                        ");
                        $stmt->execute([
                            $user_id,
                            $ens['id_utilisateur'],
                            "📅 Emploi du temps disponible",
                            $message_contenu
                        ]);
                        $nb_messages++;
                    }
                }

                $stmt = $pdo->prepare("
                    INSERT INTO emplois_temps_historique (id_emploi, id_personnel, action, details, date_action)
                    VALUES (?, ?, 'DIFFUSION', 'Emploi du temps diffusé aux enseignants', NOW())
                ");
                $stmt->execute([$id_emploi, $user_id]);

                $response['success'] = true;
                $response['message'] = 'Emploi du temps envoyé à ' . $nb_enseignants . ' enseignants' .
                                       ($nb_messages > 0 ? ' (' . $nb_messages . ' messages envoyés)' : '');
                break;

            // ============================================================
            // CRÉER UNE NOUVELLE VERSION
            // ============================================================
            case 'creer_version':
                $id_emploi_parent = (int)($_POST['id_emploi'] ?? 0);
                $motif_modification = trim($_POST['motif_modification'] ?? '');

                if($id_emploi_parent <= 0) throw new Exception('Emploi manquant.');
                if(empty($motif_modification)) throw new Exception('Veuillez indiquer le motif.');

                $stmt = $pdo->prepare("SELECT * FROM emplois_temps WHERE id_emploi = ?");
                $stmt->execute([$id_emploi_parent]);
                $parent = $stmt->fetch();

                if(!$parent) throw new Exception('Emploi du temps introuvable.');

                $stmt = $pdo->prepare("UPDATE emplois_temps SET est_actif = 0 WHERE id_emploi = ?");
                $stmt->execute([$id_emploi_parent]);

                $stmt = $pdo->prepare("
                    INSERT INTO emplois_temps (
                        id_classe, id_annee, titre, version, parent_id,
                        statut, est_actif, cree_par, date_creation,
                        motif_modification
                    ) VALUES (?, ?, ?, ?, ?, 'BROUILLON', 1, ?, NOW(), ?)
                ");
                $stmt->execute([
                    $parent['id_classe'],
                    $parent['id_annee'],
                    $parent['titre'] . ' (v' . ($parent['version'] + 1) . ')',
                    $parent['version'] + 1,
                    $id_emploi_parent,
                    $user_id,
                    $motif_modification
                ]);
                $id_nouvel_emploi = $pdo->lastInsertId();

                $stmt = $pdo->prepare("
                    INSERT INTO emplois_temps_jours (id_emploi, jour_semaine, ordre)
                    SELECT ?, jour_semaine, ordre
                    FROM emplois_temps_jours
                    WHERE id_emploi = ?
                ");
                $stmt->execute([$id_nouvel_emploi, $id_emploi_parent]);

                $stmt = $pdo->prepare("
                    INSERT INTO emplois_temps_creneaux (id_jour, heure_debut, heure_fin, ordre, est_pause, libelle_pause)
                    SELECT
                        (SELECT id_jour FROM emplois_temps_jours WHERE id_emploi = ? AND jour_semaine = j.jour_semaine),
                        c.heure_debut, c.heure_fin, c.ordre, c.est_pause, c.libelle_pause
                    FROM emplois_temps_creneaux c
                    JOIN emplois_temps_jours j ON c.id_jour = j.id_jour
                    WHERE j.id_emploi = ?
                ");
                $stmt->execute([$id_nouvel_emploi, $id_emploi_parent]);

                $stmt = $pdo->prepare("
                    INSERT INTO emplois_temps_cours (id_creneau, id_matiere, id_enseignant, salle)
                    SELECT
                        (SELECT id_creneau FROM emplois_temps_creneaux c2
                         JOIN emplois_temps_jours j2 ON c2.id_jour = j2.id_jour
                         WHERE j2.id_emploi = ?
                         AND c2.heure_debut = c.heure_debut
                         AND c2.heure_fin = c.heure_fin
                         AND j2.jour_semaine = j.jour_semaine),
                        c.id_matiere, c.id_enseignant, c.salle
                    FROM emplois_temps_cours c
                    JOIN emplois_temps_creneaux cr ON c.id_creneau = cr.id_creneau
                    JOIN emplois_temps_jours j ON cr.id_jour = j.id_jour
                    WHERE j.id_emploi = ?
                ");
                $stmt->execute([$id_nouvel_emploi, $id_emploi_parent]);

                $details_version = 'Nouvelle version créée à partir de v' . $parent['version'];

                $stmt = $pdo->prepare("
                    INSERT INTO emplois_temps_historique (id_emploi, id_personnel, action, details, date_action)
                    VALUES (?, ?, 'CREATION', ?, NOW())
                ");
                $stmt->execute([$id_nouvel_emploi, $user_id, $details_version]);

                $response['success'] = true;
                $response['data'] = ['id_emploi' => $id_nouvel_emploi];
                $response['message'] = 'Nouvelle version créée.';
                break;

            // ============================================================
            // ARCHIVER
            // ============================================================
            case 'archiver_emploi':
                $id_emploi = (int)($_POST['id_emploi'] ?? 0);
                if($id_emploi <= 0) throw new Exception('Emploi manquant.');

                $stmt = $pdo->prepare("UPDATE emplois_temps SET est_actif = 0, statut = 'TERMINE' WHERE id_emploi = ?");
                $stmt->execute([$id_emploi]);

                $stmt = $pdo->prepare("
                    INSERT INTO emplois_temps_historique (id_emploi, id_personnel, action, details, date_action)
                    VALUES (?, ?, 'ARCHIVAGE', 'Emploi du temps archivé', NOW())
                ");
                $stmt->execute([$id_emploi, $user_id]);

                $response['success'] = true;
                $response['message'] = 'Emploi du temps archivé.';
                break;

            // ============================================================
            // RÉACTIVER
            // ============================================================
            case 'reactiver_emploi':
                $id_emploi = (int)($_POST['id_emploi'] ?? 0);
                if($id_emploi <= 0) throw new Exception('Emploi manquant.');

                $stmt = $pdo->prepare("UPDATE emplois_temps SET est_actif = 1 WHERE id_emploi = ?");
                $stmt->execute([$id_emploi]);

                $stmt = $pdo->prepare("
                    INSERT INTO emplois_temps_historique (id_emploi, id_personnel, action, details, date_action)
                    VALUES (?, ?, 'MODIFICATION', 'Emploi du temps réactivé', NOW())
                ");
                $stmt->execute([$id_emploi, $user_id]);

                $response['success'] = true;
                $response['message'] = 'Emploi du temps réactivé.';
                break;

            default:
                throw new Exception('Action inconnue : ' . htmlspecialchars($action));
        }

    } catch (Throwable $e) {
        $response['success'] = false;
        $response['message'] = $e->getMessage();
        error_log('[conception_emploi AJAX] ' . $e->getMessage() . ' dans ' . $e->getFile() . ':' . $e->getLine());
    }

    echo json_encode($response);
    exit;
}

// ===== RÉCUPÉRATION DES DONNÉES =====
$id_emploi = isset($_GET['id_emploi']) ? (int)$_GET['id_emploi'] : 0;
$id_classe = isset($_GET['id_classe']) ? (int)$_GET['id_classe'] : 0;

$emploi = null;
if($id_emploi > 0) {
    $stmt = $pdo->prepare("
        SELECT e.*, c.libelle as classe_libelle, niv.libelle as niveau_libelle
        FROM emplois_temps e
        JOIN classes c ON e.id_classe = c.id_classe
        JOIN niveaux niv ON c.id_niveau = niv.id_niveau
        WHERE e.id_emploi = ?
    ");
    $stmt->execute([$id_emploi]);
    $emploi = $stmt->fetch();

    if($emploi && $id_classe == 0) {
        $id_classe = (int)$emploi['id_classe'];
    }
}

$cycle_condition = "";
if($est_responsable && !empty($cycle_responsable)) {
    $cycle_libelle = strtolower($cycle_responsable);
    if(strpos($cycle_libelle, 'crèche') !== false || strpos($cycle_libelle, 'creche') !== false) {
        $cycle_condition = "AND (niv.libelle LIKE '%CRÈCHE%' OR niv.libelle LIKE '%CRECHE%' OR niv.libelle LIKE '%BÉBÉ%' OR niv.libelle LIKE '%BEBE%')";
    } elseif(strpos($cycle_libelle, 'préscolaire') !== false || strpos($cycle_libelle, 'prescolaire') !== false) {
        $cycle_condition = "AND (niv.libelle LIKE '%PETITE%' OR niv.libelle LIKE '%MOYENNE%' OR niv.libelle LIKE '%GRANDE%' OR niv.libelle LIKE '%PRÉSCOLAIRE%' OR niv.libelle LIKE '%PRESCOLAIRE%' OR niv.libelle LIKE '%MATERNELLE%')";
    } elseif(strpos($cycle_libelle, 'collège') !== false || strpos($cycle_libelle, 'college') !== false) {
        $cycle_condition = "AND (niv.libelle LIKE '%6EME%' OR niv.libelle LIKE '%5EME%' OR niv.libelle LIKE '%4EME%' OR niv.libelle LIKE '%3EME%' OR niv.libelle LIKE '%COLLÈGE%' OR niv.libelle LIKE '%COLLEGE%')";
    } else {
        $cycle_condition = "AND (niv.libelle LIKE '%CP%' OR niv.libelle LIKE '%CE1%' OR niv.libelle LIKE '%CE2%' OR niv.libelle LIKE '%CM1%' OR niv.libelle LIKE '%CM2%' OR niv.libelle LIKE '%PRIMAIRE%')";
    }
}

$stmt = $pdo->query("
    SELECT c.id_classe, c.libelle, niv.libelle as niveau_libelle
    FROM classes c
    JOIN niveaux niv ON c.id_niveau = niv.id_niveau
    WHERE 1=1 $cycle_condition
    ORDER BY niv.libelle, c.libelle
");
$classes = $stmt->fetchAll();

$matieres_enseignants = [];
if($id_classe > 0) {
    $stmt = $pdo->prepare("
        SELECT DISTINCT m.id_matiere, m.libelle as matiere_libelle, m.coefficient,
               e.id_enseignant, e.nom, e.prenom
        FROM matieres_classes mc
        JOIN matieres m ON mc.id_matiere = m.id_matiere
        JOIN enseignants e ON mc.id_enseignant = e.id_enseignant
        WHERE mc.id_classe = ? AND e.actif = 1
        ORDER BY m.libelle
    ");
    $stmt->execute([$id_classe]);
    $matieres_enseignants = $stmt->fetchAll();
}

$jours_labels = [
    'LUNDI' => 'Lundi',
    'MARDI' => 'Mardi',
    'MERCREDI' => 'Mercredi',
    'JEUDI' => 'Jeudi',
    'VENDREDI' => 'Vendredi',
    'SAMEDI' => 'Samedi'
];

// ===== CONSTRUCTION DE LA STRUCTURE DE L'EMPLOI (VERSION ROBUSTE) =====
$structure_emploi = [];
if($id_emploi > 0) {
    // 1. Récupérer TOUS les jours de l'emploi
    $stmt = $pdo->prepare("
        SELECT * FROM emplois_temps_jours
        WHERE id_emploi = ?
        ORDER BY ordre
    ");
    $stmt->execute([$id_emploi]);
    $jours_emploi = $stmt->fetchAll();

    // 2. Initialiser la structure pour CHAQUE jour (même sans créneaux)
    foreach($jours_emploi as $jour) {
        $jour_semaine = strtoupper(trim($jour['jour_semaine']));
        $structure_emploi[$jour_semaine] = [
            'id_jour' => (int)$jour['id_jour'],
            'creneaux' => []
        ];
    }

    // 3. Récupérer tous les créneaux en une seule requête
    if(!empty($jours_emploi)) {
        $ids_jours = array_column($jours_emploi, 'id_jour');
        $placeholders = implode(',', array_fill(0, count($ids_jours), '?'));

        $stmt = $pdo->prepare("
            SELECT c.*, j.jour_semaine
            FROM emplois_temps_creneaux c
            JOIN emplois_temps_jours j ON c.id_jour = j.id_jour
            WHERE c.id_jour IN ($placeholders)
            ORDER BY j.ordre, c.ordre
        ");
        $stmt->execute($ids_jours);
        $tous_creneaux = $stmt->fetchAll();

        foreach($tous_creneaux as $creneau) {
            if (empty($creneau['id_creneau']) || (int)$creneau['id_creneau'] <= 0) {
                continue;
            }

            $cours = null;
            if(!$creneau['est_pause']) {
                $stmt = $pdo->prepare("
                    SELECT c.*, m.libelle as matiere_libelle, e.nom, e.prenom
                    FROM emplois_temps_cours c
                    JOIN matieres m ON c.id_matiere = m.id_matiere
                    JOIN enseignants e ON c.id_enseignant = e.id_enseignant
                    WHERE c.id_creneau = ?
                ");
                $stmt->execute([$creneau['id_creneau']]);
                $cours = $stmt->fetch();
            }

            $jour_semaine = strtoupper(trim($creneau['jour_semaine']));
            if(isset($structure_emploi[$jour_semaine])) {
                $structure_emploi[$jour_semaine]['creneaux'][] = [
                    'id_creneau' => $creneau['id_creneau'],
                    'heure_debut' => $creneau['heure_debut'],
                    'heure_fin' => $creneau['heure_fin'],
                    'ordre' => $creneau['ordre'],
                    'est_pause' => $creneau['est_pause'],
                    'libelle_pause' => $creneau['libelle_pause'],
                    'cours' => $cours
                ];
            }
        }
    }
}

function getStatutBadge($statut) {
    $classes = [
        'BROUILLON' => 'secondary',
        'ENVOYE_DIRECTEUR' => 'warning',
        'VALIDE_DIRECTEUR' => 'success',
        'REJETE_DIRECTEUR' => 'danger',
        'ENVOYE_ENSEIGNANTS' => 'primary',
        'TERMINE' => 'info'
    ];
    $labels = [
        'BROUILLON' => 'Brouillon',
        'ENVOYE_DIRECTEUR' => 'En attente validation (Directeur des Études)',
        'VALIDE_DIRECTEUR' => '✅ Validé par le Directeur des Études',
        'REJETE_DIRECTEUR' => '❌ Rejeté par le Directeur des Études',
        'ENVOYE_ENSEIGNANTS' => '📤 Diffusé aux enseignants (modifiable)',
        'TERMINE' => '📦 Terminé'
    ];
    return [
        'class' => $classes[$statut] ?? 'secondary',
        'label' => $labels[$statut] ?? $statut
    ];
}

function getActionLabel($action) {
    $labels = [
        'CREATION' => '🆕 Création',
        'MODIFICATION' => '✏️ Modification',
        'VALIDATION' => '✅ Validation par le Directeur',
        'REJET' => '❌ Rejet par le Directeur',
        'DIFFUSION' => '📤 Diffusion aux enseignants',
        'ARCHIVAGE' => '📦 Archivage',
        'ENVOI_DIRECTEUR' => '📨 Envoi / Renvoi au Directeur'
    ];
    return $labels[$action] ?? $action;
}

function adjustColor($hex, $percent) {
    $hex = str_replace('#', '', $hex);
    $r = hexdec(substr($hex, 0, 2));
    $g = hexdec(substr($hex, 2, 2));
    $b = hexdec(substr($hex, 4, 2));
    $r = (int)($r + (255 - $r) * $percent);
    $g = (int)($g + (255 - $g) * $percent);
    $b = (int)($b + (255 - $b) * $percent);
    return '#' . str_pad(dechex($r), 2, '0', STR_PAD_LEFT) .
                   str_pad(dechex($g), 2, '0', STR_PAD_LEFT) .
                   str_pad(dechex($b), 2, '0', STR_PAD_LEFT);
}

function hexToRgb($hex) {
    $hex = str_replace('#', '', $hex);
    $r = hexdec(substr($hex, 0, 2));
    $g = hexdec(substr($hex, 2, 2));
    $b = hexdec(substr($hex, 4, 2));
    return "$r, $g, $b";
}

$cycle_couleur = '#4A6CF7';
if($est_responsable && !empty($cycle_responsable)) {
    $libelle = strtolower($cycle_responsable);
    if(strpos($libelle, 'crèche') !== false || strpos($libelle, 'creche') !== false) {
        $cycle_couleur = '#9C27B0';
    } elseif(strpos($libelle, 'préscolaire') !== false || strpos($libelle, 'prescolaire') !== false) {
        $cycle_couleur = '#FF6B6B';
    } elseif(strpos($libelle, 'collège') !== false || strpos($libelle, 'college') !== false) {
        $cycle_couleur = '#2196F3';
    } else {
        $cycle_couleur = '#4CAF50';
    }
}

$emploi_editable = peut_etre_edite($emploi, $peut_concevoir);
$emploi_diffuse = $emploi && $emploi['statut'] === 'ENVOYE_ENSEIGNANTS';
// ===== RÉCUPÉRATION DES INFOS UTILISATEUR POUR LA SIDEBAR =====
if ($type_utilisateur === 'utilisateur') {
    $stmt = $pdo->prepare("SELECT * FROM utilisateurs WHERE id_utilisateur = ? LIMIT 1");
} elseif ($type_utilisateur === 'personnel') {
    $stmt = $pdo->prepare("SELECT * FROM personnel_administratif WHERE id_personnel = ? LIMIT 1");
} else {
    $stmt = $pdo->prepare("SELECT * FROM utilisateurs WHERE id_utilisateur = ? LIMIT 1");
}
$stmt->execute([$user_id]);
$user_info = $stmt->fetch(PDO::FETCH_ASSOC) ?: [
    'prenom' => $_SESSION['prenom'] ?? 'Utilisateur',
    'nom'    => $_SESSION['nom'] ?? '',
];

// Messages non lus pour le badge
$non_lus = 0;
try {
    $stmt = $pdo->prepare("SELECT COUNT(*) FROM messages WHERE id_destinataire = ? AND lu = 0");
    $stmt->execute([$user_id]);
    $non_lus = (int)$stmt->fetchColumn();
} catch (PDOException $e) {}

// ===== LIEN TABLEAU DE BORD =====
$dashboard_url = 'admin_responsable_dashboard.php';
if ($est_directeur) {
    $dashboard_url = 'admin_directeur_etudes.php';
} elseif ($role_nom === 'PROMOTEUR') {
    $dashboard_url = 'admin.php';
} elseif ($role_nom === 'DG' || $role_nom === 'DGA') {
    $dashboard_url = 'admin_dg.php';
}
?>
<!DOCTYPE html>
<html lang="fr">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Conception d'emploi du temps - Centre Scolaire Henri Asnath</title>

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

                <a href="<?= htmlspecialchars($dashboard_url) ?>"
                   class="d-flex align-items-center gap-2 px-3 py-2 rounded-3 mb-1 text-decoration-none fw-medium"
                   style="color: rgba(255,255,255,0.65); font-size: 0.875rem;">
                    <i class="fas fa-home" style="width: 20px; text-align: center;"></i> Tableau de bord
                </a>

                <a href="conception_emploi.php"
                   class="d-flex align-items-center gap-2 px-3 py-2 rounded-3 mb-1 text-decoration-none fw-medium"
                   style="background: rgba(212, 175, 55, 0.15); color: #D4AF37; border-left: 3px solid #D4AF37; font-size: 0.875rem;">
                    <i class="fas fa-calendar-alt" style="width: 20px; text-align: center;"></i> Emploi du temps
                </a>

                <a href="liste_eleves.php"
                   class="d-flex align-items-center gap-2 px-3 py-2 rounded-3 mb-1 text-decoration-none fw-medium"
                   style="color: rgba(255,255,255,0.65); font-size: 0.875rem;">
                    <i class="fas fa-users" style="width: 20px; text-align: center;"></i> Élèves
                </a>

                <a href="liste_enseignants.php"
                   class="d-flex align-items-center gap-2 px-3 py-2 rounded-3 mb-1 text-decoration-none fw-medium"
                   style="color: rgba(255,255,255,0.65); font-size: 0.875rem;">
                    <i class="fas fa-chalkboard-teacher" style="width: 20px; text-align: center;"></i> Enseignants
                </a>

                <p class="text-uppercase fw-bold mb-2 px-2 mt-4"
                   style="color: rgba(212, 175, 55, 0.7); font-size: 0.65rem; letter-spacing: 0.15em;">
                    Messagerie
                </p>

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
                    <?= strtoupper(substr($user_info['prenom'] ?? 'A', 0, 1) . substr($user_info['nom'] ?? 'U', 0, 1)) ?>
                </div>
                <div class="flex-grow-1 min-w-0">
                    <p class="mb-0 fw-semibold text-white text-truncate" style="font-size: 0.85rem;">
                        <?= htmlspecialchars(($user_info['prenom'] ?? '') . ' ' . ($user_info['nom'] ?? 'Utilisateur')) ?>
                    </p>
                    <span class="badge rounded-pill fw-bold text-uppercase"
                          style="background: rgba(212, 175, 55, 0.2); color: #E8C860; font-size: 0.55rem;">
                        <?= htmlspecialchars(str_replace('_', ' ', $role_nom)) ?>
                    </span>
                </div>
            </div>
        </div>

        <nav class="flex-grow-1 p-3 overflow-auto">

            <p class="text-uppercase fw-bold mb-2 px-2 mt-2"
               style="color: rgba(212, 175, 55, 0.7); font-size: 0.65rem; letter-spacing: 0.15em;">
                Menu principal
            </p>

            <a href="<?= htmlspecialchars($dashboard_url) ?>"
               class="d-flex align-items-center gap-2 px-3 py-2 rounded-3 mb-1 text-decoration-none fw-medium"
               style="color: rgba(255,255,255,0.65); font-size: 0.875rem;">
                <i class="fas fa-home" style="width: 20px; text-align: center;"></i> Tableau de bord
            </a>

            <a href="conception_emploi.php"
               class="d-flex align-items-center gap-2 px-3 py-2 rounded-3 mb-1 text-decoration-none fw-medium"
               style="background: rgba(212, 175, 55, 0.15); color: #D4AF37; border-left: 3px solid #D4AF37; font-size: 0.875rem;">
                <i class="fas fa-calendar-alt" style="width: 20px; text-align: center;"></i> Emploi du temps
            </a>

            <a href="liste_eleves.php"
               class="d-flex align-items-center gap-2 px-3 py-2 rounded-3 mb-1 text-decoration-none fw-medium"
               style="color: rgba(255,255,255,0.65); font-size: 0.875rem;">
                <i class="fas fa-users" style="width: 20px; text-align: center;"></i> Élèves
            </a>

            <a href="liste_enseignants.php"
               class="d-flex align-items-center gap-2 px-3 py-2 rounded-3 mb-1 text-decoration-none fw-medium"
               style="color: rgba(255,255,255,0.65); font-size: 0.875rem;">
                <i class="fas fa-chalkboard-teacher" style="width: 20px; text-align: center;"></i> Enseignants
            </a>

            <p class="text-uppercase fw-bold mb-2 px-2 mt-4"
               style="color: rgba(212, 175, 55, 0.7); font-size: 0.65rem; letter-spacing: 0.15em;">
                Messagerie
            </p>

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
                            <i class="fas fa-calendar-alt me-2" style="color: #D4AF37;"></i>
                            Conception d'emploi du temps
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
                    <a href="<?= htmlspecialchars($dashboard_url) ?>"
                       class="btn btn-sm rounded-pill fw-semibold"
                       style="background: rgba(10, 37, 64, 0.08); color: #0A2540; border: 1px solid rgba(10, 37, 64, 0.15); padding: 8px 18px;">
                        <i class="fas fa-home me-1"></i> Tableau de bord
                    </a>
                </div>
            </div>

            <!-- ===== BADGE CYCLE ===== -->
            <div class="mb-4">
                <span class="badge rounded-pill fw-semibold d-inline-flex align-items-center gap-2"
                      style="background: rgba(212, 175, 55, 0.15); color: #B8941F; font-size: 0.85rem; padding: 10px 20px;">
                    <i class="fas fa-calendar-alt"></i>
                    <?= $emploi ? 'Modification de l\'emploi du temps' : 'Nouvel emploi du temps' ?>
                </span>
            </div>

            <!-- ============================================================ -->
            <!-- ===== SÉLECTION CLASSE / VERSION ===== -->
            <!-- ============================================================ -->
            <div class="card border-0 rounded-4 shadow-sm mb-4">
                <div class="card-header bg-white border-bottom py-3 px-4" style="border-color: #F1F5F9 !important;">
                    <h6 class="fw-bold mb-0" style="color: #0A2540;">
                        <i class="fas fa-school me-2" style="color: #D4AF37;"></i>Sélection de la classe
                    </h6>
                </div>
                <div class="card-body p-4">
                    <form method="GET" class="row g-3 align-items-end">
                        <div class="col-md-4">
                            <label class="form-label fw-semibold small text-uppercase"
                                   style="color: #0A2540; font-size: 0.72rem; letter-spacing: 0.04em;">
                                <i class="fas fa-school me-1" style="color: #D4AF37;"></i>Classe
                            </label>
                            <select name="id_classe" onchange="this.form.submit()"
                                    class="form-select rounded-3"
                                    style="border: 2px solid #E2E8F0; padding: 10px 14px; font-size: 0.9rem;">
                                <option value="">-- Sélectionner une classe --</option>
                                <?php foreach($classes as $classe): ?>
                                    <option value="<?= (int)$classe['id_classe'] ?>" <?= $id_classe == $classe['id_classe'] ? 'selected' : '' ?>>
                                        <?= htmlspecialchars($classe['libelle']) ?> (<?= htmlspecialchars($classe['niveau_libelle']) ?>)
                                    </option>
                                <?php endforeach; ?>
                            </select>
                        </div>

                        <div class="col-md-4">
                            <label class="form-label fw-semibold small text-uppercase"
                                   style="color: #0A2540; font-size: 0.72rem; letter-spacing: 0.04em;">
                                <i class="fas fa-code-branch me-1" style="color: #D4AF37;"></i>Version
                            </label>
                            <select name="id_emploi" onchange="this.form.submit()"
                                    class="form-select rounded-3"
                                    style="border: 2px solid #E2E8F0; padding: 10px 14px; font-size: 0.9rem;">
                                <option value="">-- Sélectionner une version --</option>
                                <?php
                                if($id_classe > 0) {
                                    $stmt = $pdo->prepare("
                                        SELECT id_emploi, titre, version, est_actif, statut
                                        FROM emplois_temps
                                        WHERE id_classe = ? AND id_annee = ?
                                        ORDER BY version DESC
                                    ");
                                    $stmt->execute([$id_classe, $id_annee_active]);
                                    $versions = $stmt->fetchAll();
                                    foreach($versions as $v):
                                ?>
                                    <option value="<?= (int)$v['id_emploi'] ?>" <?= $id_emploi == $v['id_emploi'] ? 'selected' : '' ?>>
                                        v<?= (int)$v['version'] ?> - <?= $v['est_actif'] ? '✅ Active' : '📦 Archivée' ?>
                                        (<?= htmlspecialchars(getStatutBadge($v['statut'])['label']) ?>)
                                    </option>
                                <?php
                                    endforeach;
                                }
                                ?>
                            </select>
                        </div>

                        <?php if($id_classe > 0 && $peut_concevoir): ?>
                            <div class="col-md-4 d-flex gap-2">
                                <button type="button" class="btn rounded-pill fw-semibold text-white flex-grow-1"
                                        style="background: #0A2540; border: none; padding: 10px 20px;"
                                        onclick="initialiserEmploi(<?= (int)$id_classe ?>)">
                                    <i class="fas fa-plus me-1" style="color: #D4AF37;"></i> Nouvel emploi
                                </button>

                                <?php if($peut_concevoir && $emploi && $emploi_editable): ?>
                                    <button type="button" class="btn rounded-pill fw-semibold flex-grow-1"
                                            style="background: #FEF3C7; color: #92400E; border: none; padding: 10px 20px;"
                                            onclick="creerNouvelleVersion(<?= (int)$id_emploi ?>)">
                                        <i class="fas fa-code-branch me-1"></i> Nouvelle version
                                    </button>
                                <?php endif; ?>
                            </div>
                        <?php endif; ?>
                    </form>
                </div>
            </div>

            <!-- ============================================================ -->
            <!-- ===== MÉTADONNÉES EMPLOI ===== -->
            <!-- ============================================================ -->
            <?php if($id_classe > 0 && $emploi): ?>
                <div class="card border-0 rounded-4 shadow-sm mb-4">
                    <div class="card-body p-4">
                        <div class="d-flex flex-wrap gap-2 align-items-center">
                            <span class="badge rounded-pill fw-semibold"
                                  style="background: #EDE9FE; color: #5B21B6; font-size: 0.75rem; padding: 6px 14px;">
                                Version <?= (int)$emploi['version'] ?>
                            </span>

                            <?php if($emploi['est_actif']): ?>
                                <span class="badge rounded-pill fw-semibold"
                                      style="background: #DCFCE7; color: #166534; font-size: 0.75rem; padding: 6px 14px;">
                                    <i class="fas fa-check-circle me-1"></i>Active
                                </span>
                            <?php else: ?>
                                <span class="badge rounded-pill fw-semibold"
                                      style="background: #F1F5F9; color: #475569; font-size: 0.75rem; padding: 6px 14px;">
                                    <i class="fas fa-archive me-1"></i>Archivée
                                </span>
                            <?php endif; ?>

                            <?php if($emploi['parent_id']): ?>
                                <span class="badge rounded-pill fw-semibold"
                                      style="background: #DBEAFE; color: #1E40AF; font-size: 0.75rem; padding: 6px 14px;">
                                    Héritée de la version <?= (int)$emploi['version'] - 1 ?>
                                </span>
                            <?php endif; ?>

                            <?php if($emploi['motif_modification']): ?>
                                <span class="badge rounded-pill fw-semibold"
                                      style="background: #FEF3C7; color: #92400E; font-size: 0.75rem; padding: 6px 14px;">
                                    Motif : <?= htmlspecialchars($emploi['motif_modification']) ?>
                                </span>
                            <?php endif; ?>

                            <?php
                            $statut_badge = getStatutBadge($emploi['statut']);
                            $couleurs_statut = [
                                'secondary' => ['bg' => '#F1F5F9', 'color' => '#475569'],
                                'warning'   => ['bg' => '#FEF3C7', 'color' => '#92400E'],
                                'success'   => ['bg' => '#DCFCE7', 'color' => '#166534'],
                                'danger'    => ['bg' => '#FEE2E2', 'color' => '#991B1B'],
                                'primary'   => ['bg' => '#DBEAFE', 'color' => '#1E40AF'],
                                'info'      => ['bg' => '#DBEAFE', 'color' => '#1E40AF'],
                            ];
                            $sb = $couleurs_statut[$statut_badge['class']] ?? ['bg' => '#F1F5F9', 'color' => '#475569'];
                            ?>
                            <span class="badge rounded-pill fw-semibold"
                                  style="background: <?= $sb['bg'] ?>; color: <?= $sb['color'] ?>; font-size: 0.75rem; padding: 6px 14px;">
                                <?= htmlspecialchars($statut_badge['label']) ?>
                            </span>
                        </div>

                        <?php if($emploi_diffuse && $est_responsable): ?>
                            <div class="alert border-0 rounded-3 mt-3 mb-0 d-flex align-items-start"
                                 style="background: #DBEAFE; color: #1E40AF;">
                                <i class="fas fa-info-circle me-2 mt-1"></i>
                                <div class="small">
                                    Cet emploi du temps a été <strong>diffusé aux enseignants</strong>.
                                    Vous pouvez encore le modifier : toute modification devra être
                                    <strong>renvoyée au Directeur des Études</strong> pour validation,
                                    puis <strong>re-diffusée</strong> aux enseignants.
                                </div>
                            </div>
                        <?php endif; ?>
                    </div>
                </div>
            <?php endif; ?>

            <!-- ============================================================ -->
            <!-- ===== GRILLE EMPLOI DU TEMPS ===== -->
            <!-- ============================================================ -->
            <?php if($id_classe > 0 && $emploi): ?>
                <div class="card border-0 rounded-4 shadow-sm mb-4">
                    <div class="card-header bg-white border-bottom py-3 px-4 d-flex justify-content-between align-items-center flex-wrap gap-2"
                         style="border-color: #F1F5F9 !important;">
                        <h6 class="fw-bold mb-0" style="color: #0A2540;">
                            <i class="fas fa-table me-2" style="color: #D4AF37;"></i>
                            Emploi du temps — <?= htmlspecialchars($emploi['classe_libelle']) ?>
                            (<?= htmlspecialchars($emploi['niveau_libelle']) ?>)
                        </h6>

                        <?php if($emploi && $emploi_editable): ?>
                            <button type="button" class="btn btn-sm rounded-pill fw-semibold"
                                    style="background: rgba(10, 37, 64, 0.08); color: #0A2540; border: 1px solid rgba(10, 37, 64, 0.15); padding: 6px 16px;"
                                    onclick="ajouterJour(<?= (int)$id_emploi ?>)">
                                <i class="fas fa-plus me-1" style="color: #D4AF37;"></i> Ajouter un jour
                            </button>
                        <?php endif; ?>
                    </div>

                    <div class="card-body p-4">
                        <div class="row g-3" id="emploiGrid">
                            <?php
                            $jours_affiches = array_keys($structure_emploi);
                            if(!empty($jours_affiches)):
                                foreach($jours_affiches as $jour_semaine):
                                    $jour_data = $structure_emploi[$jour_semaine] ?? ['id_jour' => 0, 'creneaux' => []];
                                    $label_jour = $jours_labels[$jour_semaine] ?? $jour_semaine;
                            ?>
                                <div class="col-md-6 col-lg-4" data-jour="<?= htmlspecialchars($jour_semaine) ?>" data-id-jour="<?= (int)$jour_data['id_jour'] ?>">
                                    <div class="h-100 rounded-4 p-3" style="background: #F8FAFC; border: 1px solid #E2E8F0;">

                                        <!-- Header jour -->
                                        <div class="d-flex justify-content-between align-items-center pb-2 mb-3 border-bottom"
                                             style="border-color: #E2E8F0 !important;">
                                            <span class="fw-bold" style="color: #0A2540; font-family: 'Playfair Display', serif;">
                                                <?= htmlspecialchars($label_jour) ?>
                                            </span>
                                            <?php if($jour_data['id_jour'] > 0 && $emploi_editable): ?>
                                                <button type="button" class="btn btn-sm rounded-3"
                                                        style="background: #FEE2E2; color: #DC2626; border: none; padding: 2px 8px;"
                                                        onclick="supprimerJour(<?= (int)$jour_data['id_jour'] ?>)">
                                                    <i class="fas fa-times"></i>
                                                </button>
                                            <?php endif; ?>
                                        </div>

                                        <!-- Créneaux -->
                                        <?php if(empty($jour_data['creneaux'])): ?>
                                            <div class="text-center py-3 small fst-italic" style="color: #94A3B8;">
                                                <i class="fas fa-inbox d-block mb-1"></i>
                                                Aucun créneau pour ce jour
                                            </div>
                                        <?php else: ?>
                                            <?php foreach($jour_data['creneaux'] as $creneau):
                                                $est_pause = !empty($creneau['est_pause']);
                                                $has_cours = !empty($creneau['cours']);
                                            ?>
                                                <div class="card border-0 rounded-3 mb-2 shadow-sm"
                                                     style="background: <?= $est_pause ? '#FEF3C7' : 'white' ?>;
                                                            cursor: <?= ($emploi_editable && !$est_pause) ? 'pointer' : 'default' ?>;
                                                            transition: all 0.2s ease;"
                                                     <?= ($emploi_editable && !$est_pause) ? 'onclick="ouvrirModalCours(' . (int)$creneau['id_creneau'] . ')"' : '' ?>>
                                                    <div class="card-body p-2 position-relative">
                                                        <!-- Time -->
                                                        <div class="d-flex justify-content-between align-items-start mb-1">
                                                            <span class="small fw-bold" style="color: #64748B; font-size: 0.72rem;">
                                                                <?= substr($creneau['heure_debut'], 0, 5) ?> - <?= substr($creneau['heure_fin'], 0, 5) ?>
                                                            </span>
                                                            <?php if($est_pause): ?>
                                                                <span class="badge rounded-pill"
                                                                      style="background: #FEF3C7; color: #92400E; font-size: 0.6rem; padding: 2px 8px;">
                                                                    Pause
                                                                </span>
                                                            <?php endif; ?>
                                                        </div>

                                                        <!-- Content -->
                                                        <?php if($has_cours): ?>
                                                            <div class="fw-semibold small" style="color: #0A2540;">
                                                                <?= htmlspecialchars($creneau['cours']['matiere_libelle']) ?>
                                                            </div>
                                                            <div class="small text-secondary" style="font-size: 0.72rem;">
                                                                <i class="fas fa-user me-1"></i>
                                                                <?= htmlspecialchars($creneau['cours']['prenom'] . ' ' . $creneau['cours']['nom']) ?>
                                                                <?php if($creneau['cours']['salle']): ?>
                                                                    <span class="mx-1">·</span>
                                                                    <i class="fas fa-door-open me-1"></i>
                                                                    <?= htmlspecialchars($creneau['cours']['salle']) ?>
                                                                <?php endif; ?>
                                                            </div>
                                                        <?php elseif($est_pause): ?>
                                                            <div class="small" style="color: #92400E;">
                                                                <i class="fas fa-coffee me-1"></i>
                                                                <?= htmlspecialchars($creneau['libelle_pause'] ?? 'Pause') ?>
                                                            </div>
                                                        <?php else: ?>
                                                            <div class="small" style="color: #94A3B8;">
                                                                <i class="fas fa-plus-circle me-1"></i>
                                                                <?= $emploi_editable ? 'Cliquez pour ajouter un cours' : 'Cours non défini' ?>
                                                            </div>
                                                        <?php endif; ?>

                                                        <!-- Actions -->
                                                        <?php if($emploi_editable): ?>
                                                            <div class="position-absolute top-0 end-0 p-1">
                                                                <?php if($has_cours): ?>
                                                                    <button type="button" class="btn btn-sm rounded-circle"
                                                                            style="background: #FEE2E2; color: #DC2626; border: none; width: 24px; height: 24px; padding: 0;"
                                                                            onclick="event.stopPropagation(); supprimerCours(<?= (int)$creneau['id_creneau'] ?>)"
                                                                            title="Supprimer le cours">
                                                                        <i class="fas fa-trash" style="font-size: 0.65rem;"></i>
                                                                    </button>
                                                                <?php elseif($est_pause): ?>
                                                                    <button type="button" class="btn btn-sm rounded-circle"
                                                                            style="background: #FEE2E2; color: #DC2626; border: none; width: 24px; height: 24px; padding: 0;"
                                                                            onclick="event.stopPropagation(); supprimerCreneau(<?= (int)$creneau['id_creneau'] ?>)"
                                                                            title="Supprimer la pause">
                                                                        <i class="fas fa-trash" style="font-size: 0.65rem;"></i>
                                                                    </button>
                                                                <?php endif; ?>
                                                            </div>
                                                        <?php endif; ?>
                                                    </div>
                                                </div>
                                            <?php endforeach; ?>
                                        <?php endif; ?>

                                        <!-- Zone ajout -->
                                        <?php if($emploi_editable && $jour_data['id_jour'] > 0): ?>
                                            <button type="button" class="btn btn-sm w-100 rounded-3 mt-2 fw-semibold"
                                                    style="background: white; color: #0A2540; border: 2px dashed #CBD5E1; padding: 8px; font-size: 0.75rem;"
                                                    onmouseover="this.style.borderColor='#D4AF37'; this.style.background='#FFFBEB';"
                                                    onmouseout="this.style.borderColor='#CBD5E1'; this.style.background='white';"
                                                    onclick="ajouterCreneau(<?= (int)$jour_data['id_jour'] ?>)">
                                                <i class="fas fa-plus-circle me-1" style="color: #D4AF37;"></i> Ajouter un créneau
                                            </button>
                                            <button type="button" class="btn btn-sm w-100 rounded-3 mt-1 fw-semibold"
                                                    style="background: white; color: #0A2540; border: 2px dashed #CBD5E1; padding: 8px; font-size: 0.75rem;"
                                                    onmouseover="this.style.borderColor='#D4AF37'; this.style.background='#FFFBEB';"
                                                    onmouseout="this.style.borderColor='#CBD5E1'; this.style.background='white';"
                                                    onclick="ajouterPause(<?= (int)$jour_data['id_jour'] ?>)">
                                                <i class="fas fa-coffee me-1" style="color: #D4AF37;"></i> Ajouter une pause
                                            </button>
                                        <?php endif; ?>
                                    </div>
                                </div>
                            <?php
                                endforeach;
                            else:
                            ?>
                                <div class="col-12 text-center py-5" style="color: #94A3B8;">
                                    <i class="fas fa-calendar-alt d-block mb-3" style="font-size: 3rem; color: #CBD5E1;"></i>
                                    <h5 class="fw-bold" style="color: #0A2540;">Aucun jour défini dans cet emploi du temps</h5>
                                    <?php if($emploi_editable): ?>
                                        <button type="button" class="btn rounded-pill fw-semibold text-white mt-3"
                                                style="background: #0A2540; border: none; padding: 10px 24px;"
                                                onclick="ajouterJour(<?= (int)$id_emploi ?>)">
                                            <i class="fas fa-plus me-1" style="color: #D4AF37;"></i> Ajouter un jour
                                        </button>
                                    <?php endif; ?>
                                </div>
                            <?php endif; ?>
                        </div>

                        <!-- ===== ACTIONS ===== -->
                        <?php if($emploi): ?>
                            <div class="d-flex flex-wrap gap-2 mt-4 pt-3 border-top">
                                <?php if($est_responsable && $emploi_editable): ?>
                                    <?php if($emploi_diffuse): ?>
                                        <button type="button" class="btn rounded-pill fw-semibold"
                                                style="background: #FEF3C7; color: #92400E; border: none; padding: 10px 22px;"
                                                onclick="envoyerDirecteur(<?= (int)$id_emploi ?>)">
                                            <i class="fas fa-redo me-1"></i> Renvoyer au Directeur après modification
                                        </button>
                                    <?php else: ?>
                                        <button type="button" class="btn rounded-pill fw-semibold"
                                                style="background: #FEF3C7; color: #92400E; border: none; padding: 10px 22px;"
                                                onclick="envoyerDirecteur(<?= (int)$id_emploi ?>)">
                                            <i class="fas fa-paper-plane me-1"></i> Envoyer au Directeur des Études
                                        </button>
                                    <?php endif; ?>
                                <?php endif; ?>

                                <?php if($emploi['statut'] == 'ENVOYE_DIRECTEUR' || (in_array($emploi['statut'], ['BROUILLON', 'REJETE_DIRECTEUR'], true) && $est_directeur)): ?>
                                    <?php if($est_directeur): ?>
                                        <button type="button" class="btn rounded-pill fw-semibold text-white"
                                                style="background: #059669; border: none; padding: 10px 22px;"
                                                onclick="validerDirecteur(<?= (int)$id_emploi ?>)">
                                            <i class="fas fa-check me-1"></i> <?= in_array($emploi['statut'], ['BROUILLON', 'REJETE_DIRECTEUR'], true) ? 'Valider cet emploi du temps' : 'Valider l\'emploi du temps' ?>
                                        </button>
                                        <?php if($emploi['statut'] == 'ENVOYE_DIRECTEUR'): ?>
                                        <button type="button" class="btn rounded-pill fw-semibold text-white"
                                                style="background: #DC2626; border: none; padding: 10px 22px;"
                                                onclick="rejeterDirecteur(<?= (int)$id_emploi ?>)">
                                            <i class="fas fa-times me-1"></i> Rejeter
                                        </button>
                                        <?php endif; ?>
                                    <?php else: ?>
                                        <span class="badge rounded-pill fw-semibold"
                                              style="background: #FEF3C7; color: #92400E; font-size: 0.85rem; padding: 10px 20px;">
                                            <i class="fas fa-clock me-1"></i> En attente de validation par le Directeur des Études
                                        </span>
                                    <?php endif; ?>
                                <?php endif; ?>

                                <?php if($peut_concevoir && $emploi['statut'] == 'VALIDE_DIRECTEUR'): ?>
                                    <button type="button" class="btn rounded-pill fw-semibold text-white"
                                            style="background: #2563EB; border: none; padding: 10px 22px;"
                                            onclick="envoyerEnseignants(<?= (int)$id_emploi ?>)">
                                        <i class="fas fa-users me-1"></i> Diffuser aux enseignants
                                    </button>
                                <?php endif; ?>

                                <?php if($est_responsable && $emploi['statut'] == 'ENVOYE_ENSEIGNANTS'): ?>
                                    <button type="button" class="btn rounded-pill fw-semibold"
                                            style="background: #F1F5F9; color: #475569; border: none; padding: 10px 22px;"
                                            onclick="archiverEmploi(<?= (int)$id_emploi ?>)">
                                        <i class="fas fa-archive me-1"></i> Archiver
                                    </button>
                                    <span class="badge rounded-pill fw-semibold"
                                          style="background: #DCFCE7; color: #166534; font-size: 0.85rem; padding: 10px 20px;">
                                        <i class="fas fa-check-circle me-1"></i> Diffusé — modifiable et renvoyable au Directeur
                                    </span>
                                <?php endif; ?>

                                <?php if($est_responsable && $emploi['est_actif'] == 0 && $emploi['statut'] == 'TERMINE'): ?>
                                    <button type="button" class="btn rounded-pill fw-semibold text-white"
                                            style="background: #2563EB; border: none; padding: 10px 22px;"
                                            onclick="reactiverEmploi(<?= (int)$id_emploi ?>)">
                                        <i class="fas fa-undo me-1"></i> Réactiver
                                    </button>
                                <?php endif; ?>

                                <?php if($emploi['statut'] == 'REJETE_DIRECTEUR' && $emploi['motif_rejet']): ?>
                                    <div class="alert border-0 rounded-3 w-100 mb-0 mt-2 d-flex align-items-start"
                                         style="background: #FEE2E2; color: #991B1B;">
                                        <i class="fas fa-exclamation-circle me-2 mt-1"></i>
                                        <div class="small">
                                            <strong>Motif du rejet :</strong> <?= htmlspecialchars($emploi['motif_rejet']) ?>
                                        </div>
                                    </div>
                                <?php endif; ?>
                            </div>
                        <?php endif; ?>
                    </div>
                </div>
            <?php endif; ?>

            <!-- ============================================================ -->
            <!-- ===== HISTORIQUE ===== -->
            <!-- ============================================================ -->
            <?php
            if($id_emploi > 0) {
                $stmt = $pdo->prepare("
                    SELECT h.*, pa.nom, pa.prenom
                    FROM emplois_temps_historique h
                    LEFT JOIN personnel_administratif pa ON h.id_personnel = pa.id_personnel
                    WHERE h.id_emploi = ?
                    ORDER BY h.date_action DESC
                    LIMIT 20
                ");
                $stmt->execute([$id_emploi]);
                $historique = $stmt->fetchAll();
                if(!empty($historique)):
            ?>
                <div class="card border-0 rounded-4 shadow-sm mb-4">
                    <div class="card-body p-4">
                        <h6 class="fw-bold mb-3" style="color: #0A2540;">
                            <i class="fas fa-history me-2" style="color: #D4AF37;"></i>
                            Historique des modifications
                        </h6>

                        <div class="table-responsive">
                            <table class="table align-middle mb-0">
                                <thead>
                                    <tr class="border-bottom">
                                        <th class="text-uppercase fw-bold text-secondary" style="font-size: 0.7rem; letter-spacing: 0.05em;">Date</th>
                                        <th class="text-uppercase fw-bold text-secondary" style="font-size: 0.7rem; letter-spacing: 0.05em;">Action</th>
                                        <th class="text-uppercase fw-bold text-secondary" style="font-size: 0.7rem; letter-spacing: 0.05em;">Utilisateur</th>
                                        <th class="text-uppercase fw-bold text-secondary" style="font-size: 0.7rem; letter-spacing: 0.05em;">Détails</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    <?php foreach($historique as $h): ?>
                                        <tr class="border-bottom">
                                            <td class="small text-secondary">
                                                <?= date('d/m/Y H:i', strtotime($h['date_action'])) ?>
                                            </td>
                                            <td>
                                                <span class="badge rounded-pill fw-semibold"
                                                      style="background: #F1F5F9; color: #475569; font-size: 0.7rem; padding: 5px 12px;">
                                                    <?= htmlspecialchars(getActionLabel($h['action'])) ?>
                                                </span>
                                            </td>
                                            <td class="small text-secondary">
                                                <?= htmlspecialchars(trim(($h['prenom'] ?? '') . ' ' . ($h['nom'] ?? '')) ?: 'Utilisateur supprimé') ?>
                                            </td>
                                            <td class="small text-secondary">
                                                <?= htmlspecialchars($h['details'] ?? '—') ?>
                                            </td>
                                        </tr>
                                    <?php endforeach; ?>
                                </tbody>
                            </table>
                        </div>
                    </div>
                </div>
            <?php endif; } ?>

            <!-- ===== FOOTER ===== -->
            <div class="text-center text-secondary py-4 mt-4 border-top">
                <small>&copy; <?= date('Y') ?> Centre Scolaire Henri Asnath — Tous droits réservés</small>
            </div>

        </div>
    </main>

</div>

<!-- ============================================================ -->
<!-- ===== MODAL AJOUTER COURS ===== -->
<!-- ============================================================ -->
<div class="modal fade" id="modalCours" tabindex="-1">
    <div class="modal-dialog modal-dialog-centered">
        <div class="modal-content border-0 rounded-4 overflow-hidden">
            <div class="modal-header text-white border-0"
                 style="background: linear-gradient(135deg, #0A2540 0%, #1E3A5F 100%);">
                <h5 class="modal-title fw-bold">
                    <i class="fas fa-book me-2" style="color: #D4AF37;"></i>Configurer le cours
                </h5>
                <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal"></button>
            </div>
            <div class="modal-body p-4">
                <input type="hidden" id="creneauId">
                <div class="mb-3">
                    <label class="form-label fw-semibold small text-uppercase"
                           style="color: #0A2540; font-size: 0.72rem; letter-spacing: 0.04em;">
                        <i class="fas fa-book me-1" style="color: #D4AF37;"></i>Matière <span class="text-danger">*</span>
                    </label>
                    <select id="matiereSelect" class="form-select rounded-3"
                            style="border: 2px solid #E2E8F0; padding: 10px 14px; font-size: 0.9rem;">
                        <option value="">-- Sélectionner une matière --</option>
                        <?php foreach($matieres_enseignants as $item): ?>
                            <option value="<?= (int)$item['id_matiere'] ?>" data-enseignant="<?= (int)$item['id_enseignant'] ?>">
                                <?= htmlspecialchars($item['matiere_libelle']) ?>
                            </option>
                        <?php endforeach; ?>
                    </select>
                    <?php if(empty($matieres_ensEignants)): ?>
                        <div class="alert border-0 rounded-3 mt-2 small d-flex align-items-start"
                             style="background: #FEE2E2; color: #991B1B;">
                            <i class="fas fa-exclamation-triangle me-2 mt-1"></i>
                            <div>
                                Aucune matière associée à cette classe. Veuillez d'abord affecter des matières et enseignants à la classe.
                            </div>
                        </div>
                    <?php endif; ?>
                </div>
                <div class="mb-3">
                    <label class="form-label fw-semibold small text-uppercase"
                           style="color: #0A2540; font-size: 0.72rem; letter-spacing: 0.04em;">
                        <i class="fas fa-user me-1" style="color: #D4AF37;"></i>Enseignant
                    </label>
                    <input type="text" id="enseignantInfo" readonly
                           class="form-control rounded-3"
                           style="background: #F1F5F9; border: 2px solid #E2E8F0; padding: 10px 14px; font-size: 0.9rem;">
                </div>
                <div class="mb-3">
                    <label class="form-label fw-semibold small text-uppercase"
                           style="color: #0A2540; font-size: 0.72rem; letter-spacing: 0.04em;">
                        <i class="fas fa-door-open me-1" style="color: #D4AF37;"></i>Salle
                    </label>
                    <input type="text" id="salleInput" placeholder="Ex : Salle 101"
                           class="form-control rounded-3"
                           style="border: 2px solid #E2E8F0; padding: 10px 14px; font-size: 0.9rem;">
                </div>
            </div>
            <div class="modal-footer border-0">
                <button type="button" class="btn rounded-pill fw-semibold px-4"
                        style="background: #F1F5F9; color: #64748B; border: none; padding: 10px 24px;"
                        data-bs-dismiss="modal">
                    Annuler
                </button>
                <button type="button" class="btn rounded-pill fw-semibold text-white px-4"
                        style="background: #0A2540; border: none; padding: 10px 24px;"
                        onclick="enregistrerCours()">
                    <i class="fas fa-save me-1" style="color: #D4AF37;"></i> Enregistrer
                </button>
            </div>
        </div>
    </div>
</div>

<!-- ============================================================ -->
<!-- ===== MODAL NOUVELLE VERSION ===== -->
<!-- ============================================================ -->
<div class="modal fade" id="modalNouvelleVersion" tabindex="-1">
    <div class="modal-dialog modal-dialog-centered">
        <div class="modal-content border-0 rounded-4 overflow-hidden">
            <div class="modal-header text-white border-0"
                 style="background: linear-gradient(135deg, #0A2540 0%, #1E3A5F 100%);">
                <h5 class="modal-title fw-bold">
                    <i class="fas fa-code-branch me-2" style="color: #D4AF37;"></i>Créer une nouvelle version
                </h5>
                <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal"></button>
            </div>
            <div class="modal-body p-4">
                <div class="alert border-0 rounded-3 mb-3 small d-flex align-items-start"
                     style="background: #DBEAFE; color: #1E40AF;">
                    <i class="fas fa-info-circle me-2 mt-1"></i>
                    <div>
                        Une nouvelle version sera créée à partir de la version actuelle.
                        L'ancienne version sera archivée mais restera consultable.
                    </div>
                </div>
                <div class="mb-3">
                    <label class="form-label fw-semibold small text-uppercase"
                           style="color: #0A2540; font-size: 0.72rem; letter-spacing: 0.04em;">
                        <i class="fas fa-comment me-1" style="color: #D4AF37;"></i>Motif de la modification <span class="text-danger">*</span>
                    </label>
                    <textarea id="motifModification" rows="3"
                              placeholder="Décrivez les modifications apportées..."
                              class="form-control rounded-3"
                              style="border: 2px solid #E2E8F0; padding: 10px 14px; font-size: 0.9rem;"></textarea>
                </div>
            </div>
            <div class="modal-footer border-0">
                <button type="button" class="btn rounded-pill fw-semibold px-4"
                        style="background: #F1F5F9; color: #64748B; border: none; padding: 10px 24px;"
                        data-bs-dismiss="modal">
                    Annuler
                </button>
                <button type="button" class="btn rounded-pill fw-semibold px-4"
                        style="background: #FEF3C7; color: #92400E; border: none; padding: 10px 24px;"
                        onclick="confirmerNouvelleVersion(<?= (int)$id_emploi ?>)">
                    <i class="fas fa-code-branch me-1"></i> Créer la nouvelle version
                </button>
            </div>
        </div>
    </div>
</div>

<!-- ============================================================ -->
<!-- ===== MODAL AJOUTER CRÉNEAU ===== -->
<!-- ============================================================ -->
<div class="modal fade" id="modalCreneau" tabindex="-1">
    <div class="modal-dialog modal-dialog-centered">
        <div class="modal-content border-0 rounded-4 overflow-hidden">
            <div class="modal-header text-white border-0"
                 style="background: linear-gradient(135deg, #0A2540 0%, #1E3A5F 100%);">
                <h5 class="modal-title fw-bold">
                    <i class="fas fa-clock me-2" style="color: #D4AF37;"></i>Ajouter un créneau
                </h5>
                <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal"></button>
            </div>
            <div class="modal-body p-4">
                <input type="hidden" id="creneauIdJour">
                <div class="row g-3">
                    <div class="col-6">
                        <label class="form-label fw-semibold small text-uppercase"
                               style="color: #0A2540; font-size: 0.72rem; letter-spacing: 0.04em;">
                            <i class="fas fa-clock me-1" style="color: #D4AF37;"></i>Heure de début <span class="text-danger">*</span>
                        </label>
                        <input type="time" id="creneauHeureDebut" required
                               class="form-control rounded-3"
                               style="border: 2px solid #E2E8F0; padding: 10px 14px; font-size: 0.9rem;">
                    </div>
                    <div class="col-6">
                        <label class="form-label fw-semibold small text-uppercase"
                               style="color: #0A2540; font-size: 0.72rem; letter-spacing: 0.04em;">
                            <i class="fas fa-clock me-1" style="color: #D4AF37;"></i>Heure de fin <span class="text-danger">*</span>
                        </label>
                        <input type="time" id="creneauHeureFin" required
                               class="form-control rounded-3"
                               style="border: 2px solid #E2E8F0; padding: 10px 14px; font-size: 0.9rem;">
                    </div>
                </div>
            </div>
            <div class="modal-footer border-0">
                <button type="button" class="btn rounded-pill fw-semibold px-4"
                        style="background: #F1F5F9; color: #64748B; border: none; padding: 10px 24px;"
                        data-bs-dismiss="modal">
                    Annuler
                </button>
                <button type="button" class="btn rounded-pill fw-semibold text-white px-4"
                        style="background: #0A2540; border: none; padding: 10px 24px;"
                        onclick="confirmerAjoutCreneau()">
                    <i class="fas fa-save me-1" style="color: #D4AF37;"></i> Ajouter
                </button>
            </div>
        </div>
    </div>
</div>

<!-- ============================================================ -->
<!-- ===== MODAL AJOUTER PAUSE ===== -->
<!-- ============================================================ -->
<div class="modal fade" id="modalPause" tabindex="-1">
    <div class="modal-dialog modal-dialog-centered">
        <div class="modal-content border-0 rounded-4 overflow-hidden">
            <div class="modal-header text-white border-0"
                 style="background: linear-gradient(135deg, #D97706 0%, #92400E 100%);">
                <h5 class="modal-title fw-bold">
                    <i class="fas fa-coffee me-2"></i>Ajouter une pause
                </h5>
                <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal"></button>
            </div>
            <div class="modal-body p-4">
                <input type="hidden" id="pauseIdJour">
                <div class="row g-3 mb-3">
                    <div class="col-6">
                        <label class="form-label fw-semibold small text-uppercase"
                               style="color: #0A2540; font-size: 0.72rem; letter-spacing: 0.04em;">
                            <i class="fas fa-clock me-1" style="color: #D4AF37;"></i>Heure de début <span class="text-danger">*</span>
                        </label>
                        <input type="time" id="pauseHeureDebut" required
                               class="form-control rounded-3"
                               style="border: 2px solid #E2E8F0; padding: 10px 14px; font-size: 0.9rem;">
                    </div>
                    <div class="col-6">
                        <label class="form-label fw-semibold small text-uppercase"
                               style="color: #0A2540; font-size: 0.72rem; letter-spacing: 0.04em;">
                            <i class="fas fa-clock me-1" style="color: #D4AF37;"></i>Heure de fin <span class="text-danger">*</span>
                        </label>
                        <input type="time" id="pauseHeureFin" required
                               class="form-control rounded-3"
                               style="border: 2px solid #E2E8F0; padding: 10px 14px; font-size: 0.9rem;">
                    </div>
                </div>
                <div class="mb-3">
                    <label class="form-label fw-semibold small text-uppercase"
                           style="color: #0A2540; font-size: 0.72rem; letter-spacing: 0.04em;">
                        <i class="fas fa-tag me-1" style="color: #D4AF37;"></i>Libellé
                    </label>
                    <input type="text" id="pauseLibelle" value="Pause" placeholder="Ex : Récréation, Déjeuner..."
                           class="form-control rounded-3"
                           style="border: 2px solid #E2E8F0; padding: 10px 14px; font-size: 0.9rem;">
                </div>
            </div>
            <div class="modal-footer border-0">
                <button type="button" class="btn rounded-pill fw-semibold px-4"
                        style="background: #F1F5F9; color: #64748B; border: none; padding: 10px 24px;"
                        data-bs-dismiss="modal">
                    Annuler
                </button>
                <button type="button" class="btn rounded-pill fw-semibold text-white px-4"
                        style="background: #D97706; border: none; padding: 10px 24px;"
                        onclick="confirmerAjoutPause()">
                    <i class="fas fa-save me-1"></i> Ajouter
                </button>
            </div>
        </div>
    </div>
</div>

<!-- ============================================================ -->
<!-- ===== MODAL AJOUTER JOUR ===== -->
<!-- ============================================================ -->
<div class="modal fade" id="modalJour" tabindex="-1">
    <div class="modal-dialog modal-dialog-centered">
        <div class="modal-content border-0 rounded-4 overflow-hidden">
            <div class="modal-header text-white border-0"
                 style="background: linear-gradient(135deg, #0A2540 0%, #1E3A5F 100%);">
                <h5 class="modal-title fw-bold">
                    <i class="fas fa-calendar-plus me-2" style="color: #D4AF37;"></i>Ajouter un jour
                </h5>
                <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal"></button>
            </div>
            <div class="modal-body p-4">
                <input type="hidden" id="jourIdEmploi">
                <label class="form-label fw-semibold small text-uppercase"
                       style="color: #0A2540; font-size: 0.72rem; letter-spacing: 0.04em;">
                    <i class="fas fa-calendar-day me-1" style="color: #D4AF37;"></i>Jour de la semaine <span class="text-danger">*</span>
                </label>
                <select id="jourSemaineSelect" class="form-select rounded-3"
                        style="border: 2px solid #E2E8F0; padding: 10px 14px; font-size: 0.9rem;">
                    <option value="">-- Choisir un jour --</option>
                    <option value="LUNDI">Lundi</option>
                    <option value="MARDI">Mardi</option>
                    <option value="MERCREDI">Mercredi</option>
                    <option value="JEUDI">Jeudi</option>
                    <option value="VENDREDI">Vendredi</option>
                    <option value="SAMEDI">Samedi</option>
                </select>
            </div>
            <div class="modal-footer border-0">
                <button type="button" class="btn rounded-pill fw-semibold px-4"
                        style="background: #F1F5F9; color: #64748B; border: none; padding: 10px 24px;"
                        data-bs-dismiss="modal">
                    Annuler
                </button>
                <button type="button" class="btn rounded-pill fw-semibold text-white px-4"
                        style="background: #0A2540; border: none; padding: 10px 24px;"
                        onclick="confirmerAjoutJour()">
                    <i class="fas fa-save me-1" style="color: #D4AF37;"></i> Ajouter
                </button>
            </div>
        </div>
    </div>
</div>

<!-- ===== BOOTSTRAP JS ===== -->
<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/js/bootstrap.bundle.min.js"></script>

<script>
const modalCours = new bootstrap.Modal(document.getElementById('modalCours'));
const modalNouvelleVersion = new bootstrap.Modal(document.getElementById('modalNouvelleVersion'));
const modalCreneau = new bootstrap.Modal(document.getElementById('modalCreneau'));
const modalPause = new bootstrap.Modal(document.getElementById('modalPause'));
const modalJour = new bootstrap.Modal(document.getElementById('modalJour'));

const ID_EMPLOI = <?= (int)$id_emploi ?>;
const ID_CLASSE = <?= (int)$id_classe ?>;
const EST_RESPONSABLE = <?= $est_responsable ? 'true' : 'false' ?>;
const STATUT_EMPLOI = <?= json_encode($emploi['statut'] ?? '') ?>;

function ajaxPost(body) {
    return fetch(window.location.href, {
        method: 'POST',
        headers: {
            'Content-Type': 'application/x-www-form-urlencoded',
            'X-Requested-With': 'XMLHttpRequest'
        },
        body: body
    })
    .then(async response => {
        const text = await response.text();
        let data;
        try {
            data = JSON.parse(text);
        } catch (e) {
            console.error('Réponse non-JSON du serveur :', text);
            throw new Error('Le serveur a renvoyé une réponse invalide.');
        }
        return data;
    });
}

/* ============================================================ */
/* ===== COURS ===== */
/* ============================================================ */
function ouvrirModalCours(idCreneau) {
    if (!idCreneau || idCreneau <= 0) {
        alert('Erreur : identifiant du créneau invalide. Rechargez la page.');
        return;
    }
    document.getElementById('creneauId').value = idCreneau;
    document.getElementById('matiereSelect').value = '';
    document.getElementById('salleInput').value = '';
    document.getElementById('enseignantInfo').value = '';
    modalCours.show();
}

function updateEnseignantInfo() {
    const select = document.getElementById('matiereSelect');
    const selected = select.options[select.selectedIndex];
    const enseignantInfo = document.getElementById('enseignantInfo');
    if (selected && selected.value) {
        const matieres = <?= json_encode($matieres_enseignants) ?>;
        const trouve = matieres.find(m => m.id_matiere == selected.value);
        enseignantInfo.value = trouve ? trouve.prenom + ' ' + trouve.nom : '';
    } else {
        enseignantInfo.value = '';
    }
}

document.getElementById('matiereSelect').addEventListener('change', updateEnseignantInfo);

function enregistrerCours() {
    const idCreneau = document.getElementById('creneauId').value;
    const idMatiere = document.getElementById('matiereSelect').value;
    const salle = document.getElementById('salleInput').value;

    if (!idCreneau || idCreneau <= 0) { alert('Erreur : identifiant du créneau manquant.'); return; }
    if (!idMatiere) { alert('Veuillez sélectionner une matière.'); return; }
    if (!ID_EMPLOI) { alert('Identifiant de l\'emploi du temps manquant.'); return; }

    ajaxPost('action=sauvegarder_creneau&id_emploi=' + ID_EMPLOI
        + '&id_creneau=' + encodeURIComponent(idCreneau)
        + '&id_matiere=' + encodeURIComponent(idMatiere)
        + '&salle=' + encodeURIComponent(salle))
    .then(data => {
        if (data.success) { modalCours.hide(); location.reload(); }
        else { alert(data.message || 'Erreur.'); }
    })
    .catch(err => alert('Erreur : ' + err.message));
}

function supprimerCours(idCreneau) {
    if (!confirm('Supprimer ce cours ?')) return;
    ajaxPost('action=supprimer_cours&id_emploi=' + ID_EMPLOI + '&id_creneau=' + idCreneau)
    .then(data => { if (data.success) location.reload(); else alert(data.message); })
    .catch(err => alert('Erreur : ' + err.message));
}

function supprimerCreneau(idCreneau) {
    if (!confirm('Supprimer ce créneau ?')) return;
    ajaxPost('action=supprimer_creneau&id_emploi=' + ID_EMPLOI + '&id_creneau=' + idCreneau)
    .then(data => { if (data.success) location.reload(); else alert(data.message); })
    .catch(err => alert('Erreur : ' + err.message));
}

/* ============================================================ */
/* ===== CRÉNEAU ===== */
/* ============================================================ */
function ajouterCreneau(idJour) {
    if (!idJour || idJour <= 0) { alert('Erreur : identifiant du jour invalide.'); return; }
    document.getElementById('creneauIdJour').value = idJour;
    document.getElementById('creneauHeureDebut').value = '';
    document.getElementById('creneauHeureFin').value = '';
    modalCreneau.show();
}

function confirmerAjoutCreneau() {
    const idJour = document.getElementById('creneauIdJour').value;
    const heureDebut = document.getElementById('creneauHeureDebut').value;
    const heureFin = document.getElementById('creneauHeureFin').value;

    if (!heureDebut) { alert('Veuillez saisir l\'heure de début.'); return; }
    if (!heureFin) { alert('Veuillez saisir l\'heure de fin.'); return; }
    if (heureFin <= heureDebut) { alert('L\'heure de fin doit être après l\'heure de début.'); return; }

    ajaxPost('action=ajouter_creneau&id_emploi=' + ID_EMPLOI
        + '&id_jour=' + idJour
        + '&heure_debut=' + encodeURIComponent(heureDebut)
        + '&heure_fin=' + encodeURIComponent(heureFin))
    .then(data => {
        if (data.success) { modalCreneau.hide(); location.reload(); }
        else { alert(data.message); }
    })
    .catch(err => alert('Erreur : ' + err.message));
}

/* ============================================================ */
/* ===== PAUSE ===== */
/* ============================================================ */
function ajouterPause(idJour) {
    if (!idJour || idJour <= 0) { alert('Erreur : identifiant du jour invalide.'); return; }
    document.getElementById('pauseIdJour').value = idJour;
    document.getElementById('pauseHeureDebut').value = '';
    document.getElementById('pauseHeureFin').value = '';
    document.getElementById('pauseLibelle').value = 'Pause';
    modalPause.show();
}

function confirmerAjoutPause() {
    const idJour = document.getElementById('pauseIdJour').value;
    const heureDebut = document.getElementById('pauseHeureDebut').value;
    const heureFin = document.getElementById('pauseHeureFin').value;
    const libelle = document.getElementById('pauseLibelle').value.trim() || 'Pause';

    if (!heureDebut) { alert('Veuillez saisir l\'heure de début.'); return; }
    if (!heureFin) { alert('Veuillez saisir l\'heure de fin.'); return; }
    if (heureFin <= heureDebut) { alert('L\'heure de fin doit être après l\'heure de début.'); return; }

    ajaxPost('action=ajouter_pause&id_emploi=' + ID_EMPLOI
        + '&id_jour=' + idJour
        + '&heure_debut=' + encodeURIComponent(heureDebut)
        + '&heure_fin=' + encodeURIComponent(heureFin)
        + '&libelle=' + encodeURIComponent(libelle))
    .then(data => {
        if (data.success) { modalPause.hide(); location.reload(); }
        else { alert(data.message); }
    })
    .catch(err => alert('Erreur : ' + err.message));
}

/* ============================================================ */
/* ===== JOUR ===== */
/* ============================================================ */
function ajouterJour(idEmploi) {
    if (!idEmploi || idEmploi <= 0) { alert('Erreur : identifiant de l\'emploi invalide.'); return; }
    document.getElementById('jourIdEmploi').value = idEmploi;
    document.getElementById('jourSemaineSelect').value = '';
    modalJour.show();
}

function confirmerAjoutJour() {
    const idEmploi = document.getElementById('jourIdEmploi').value;
    const jourSemaine = document.getElementById('jourSemaineSelect').value;

    if (!jourSemaine) { alert('Veuillez choisir un jour.'); return; }

    ajaxPost('action=ajouter_jour&id_emploi=' + idEmploi + '&jour_semaine=' + encodeURIComponent(jourSemaine))
    .then(data => {
        if (data.success) { modalJour.hide(); location.reload(); }
        else { alert(data.message); }
    })
    .catch(err => alert('Erreur : ' + err.message));
}

function supprimerJour(idJour) {
    if (!confirm('Supprimer ce jour et tous ses créneaux ?')) return;
    ajaxPost('action=supprimer_jour&id_emploi=' + ID_EMPLOI + '&id_jour=' + idJour)
    .then(data => { if (data.success) location.reload(); else alert(data.message); })
    .catch(err => alert('Erreur : ' + err.message));
}

/* ============================================================ */
/* ===== ACTIONS EMPLOI ===== */
/* ============================================================ */
function initialiserEmploi(idClasse) {
    if (!confirm('Initialiser un nouvel emploi du temps pour cette classe ?')) return;
    ajaxPost('action=initialiser_emploi&id_classe=' + idClasse)
    .then(data => {
        if (data.success && data.data && data.data.id_emploi) {
            window.location.href = 'conception_emploi.php?id_emploi=' + data.data.id_emploi + '&id_classe=' + idClasse;
        } else if (data.success) {
            location.reload();
        } else {
            alert(data.message || 'Erreur.');
        }
    })
    .catch(err => alert('Erreur : ' + err.message));
}

function envoyerDirecteur(idEmploi) {
    const dejaDiffuse = STATUT_EMPLOI === 'ENVOYE_ENSEIGNANTS';
    const msg = dejaDiffuse
        ? 'Cet emploi a déjà été diffusé aux enseignants.\n\nLe renvoyer au Directeur annulera la diffusion actuelle et nécessitera une nouvelle validation puis une re-diffusion.\n\nContinuer ?'
        : 'Envoyer cet emploi du temps au Directeur des études pour validation ?';
    if (!confirm(msg)) return;
    ajaxPost('action=envoyer_directeur&id_emploi=' + idEmploi)
    .then(data => {
        if (data.success) { alert(data.message); location.reload(); }
        else alert(data.message);
    })
    .catch(err => alert('Erreur : ' + err.message));
}

function validerDirecteur(idEmploi) {
    if (!confirm('Valider cet emploi du temps ? Il pourra ensuite être diffusé directement aux enseignants.')) return;
    ajaxPost('action=valider_directeur&id_emploi=' + idEmploi)
    .then(data => {
        if (data.success) { alert(data.message); location.reload(); }
        else alert(data.message);
    })
    .catch(err => alert('Erreur : ' + err.message));
}

function rejeterDirecteur(idEmploi) {
    const motif = prompt('Motif du rejet :');
    if (motif === null) return;
    if (!motif.trim()) { alert('Veuillez indiquer un motif.'); return; }
    ajaxPost('action=rejeter_directeur&id_emploi=' + idEmploi + '&motif_rejet=' + encodeURIComponent(motif))
    .then(data => {
        if (data.success) { alert(data.message); location.reload(); }
        else alert(data.message);
    })
    .catch(err => alert('Erreur : ' + err.message));
}

function envoyerEnseignants(idEmploi) {
    if (!confirm('Diffuser cet emploi du temps aux enseignants de la classe ?')) return;
    ajaxPost('action=envoyer_enseignants&id_emploi=' + idEmploi)
    .then(data => {
        if (data.success) { alert(data.message); location.reload(); }
        else alert(data.message);
    })
    .catch(err => alert('Erreur : ' + err.message));
}

function creerNouvelleVersion(idEmploi) {
    modalNouvelleVersion.show();
}

function confirmerNouvelleVersion(idEmploi) {
    const motif = document.getElementById('motifModification').value.trim();
    if (!motif) { alert('Veuillez indiquer le motif.'); return; }
    ajaxPost('action=creer_version&id_emploi=' + idEmploi + '&motif_modification=' + encodeURIComponent(motif))
    .then(data => {
        if (data.success && data.data && data.data.id_emploi) {
            modalNouvelleVersion.hide();
            location.href = 'conception_emploi.php?id_emploi=' + data.data.id_emploi + '&id_classe=' + ID_CLASSE;
        } else {
            alert(data.message || 'Erreur.');
        }
    })
    .catch(err => alert('Erreur : ' + err.message));
}

function archiverEmploi(idEmploi) {
    if (!confirm('Archiver cet emploi du temps ? Il restera consultable mais ne sera plus actif.')) return;
    ajaxPost('action=archiver_emploi&id_emploi=' + idEmploi)
    .then(data => {
        if (data.success) { alert(data.message); location.reload(); }
        else alert(data.message);
    })
    .catch(err => alert('Erreur : ' + err.message));
}

function reactiverEmploi(idEmploi) {
    if (!confirm('Réactiver cet emploi du temps ?')) return;
    ajaxPost('action=reactiver_emploi&id_emploi=' + idEmploi)
    .then(data => {
        if (data.success) { alert(data.message); location.reload(); }
        else alert(data.message);
    })
    .catch(err => alert('Erreur : ' + err.message));
}
</script>

</body>
</html>