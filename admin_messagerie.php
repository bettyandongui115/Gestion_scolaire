<?php
// admin_messagerie.php - Système de messagerie universel
session_start();

if (!isset($_SESSION['user_id'])) {
    header('Location: login.php');
    exit;
}

require_once 'database.php';

// =========================================================
// CONFIGURATION UTILISATEUR
// =========================================================
$type_utilisateur = $_SESSION['type_utilisateur'] ?? '';
$user_id = (int)$_SESSION['user_id'];
$id_parent = $user_id;
$type_expediteur = 'utilisateur';
$user = null;
$role_nom = 'UTILISATEUR';

if ($type_utilisateur === 'enseignant') {
    $type_expediteur = 'enseignant';
    $stmt = $pdo->prepare("SELECT e.*, COALESCE(r.nom_role, 'ENSEIGNANT') AS nom_role
                           FROM enseignants e
                           LEFT JOIN roles r ON e.id_role = r.id_role
                           WHERE e.id_enseignant = ?");
    $stmt->execute([$user_id]);
    $user = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!$user || (int)$user['actif'] !== 1) {
        header('Location: logout.php');
        exit;
    }
    $role_nom = $user['nom_role'] ?? 'ENSEIGNANT';

} elseif ($type_utilisateur === 'personnel') {
    $type_expediteur = 'personnel';
    $stmt = $pdo->prepare("SELECT p.*, r.nom_role
                           FROM personnel_administratif p
                           LEFT JOIN roles r ON p.id_role = r.id_role
                           WHERE p.id_personnel = ?");
    $stmt->execute([$user_id]);
    $user = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!$user || (int)$user['actif'] !== 1) {
        header('Location: logout.php');
        exit;
    }
    $role_nom = $user['nom_role'] ?? 'PERSONNEL';

} elseif ($type_utilisateur === 'parent') {
    $type_expediteur = 'parent_tuteur';
    $stmt = $pdo->prepare("SELECT * FROM parents_tuteurs WHERE id_parent = ?");
    $stmt->execute([$user_id]);
    $user = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!$user) {
        header('Location: logout.php');
        exit;
    }
    $role_nom = 'PARENT';

} else {
    $type_expediteur = 'utilisateur';
    $stmt = $pdo->prepare("SELECT u.*, r.nom_role
                           FROM utilisateurs u
                           LEFT JOIN roles r ON u.id_role = r.id_role
                           WHERE u.id_utilisateur = ?");
    $stmt->execute([$user_id]);
    $user = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!$user || (int)$user['actif'] !== 1) {
        header('Location: logout.php');
        exit;
    }
    $role_nom = $user['nom_role'] ?? 'UTILISATEUR';
}

// Les parents sont stockés dans parents_tuteurs pour la réception.
$type_destinataire_courant = ($type_expediteur === 'parent_tuteur') ? 'parent_tuteur' : $type_expediteur;
$id_destinataire_courant = $user_id;

if ($type_expediteur === 'parent_tuteur') {
    // Les parents n'ont pas de compte utilisateur : on garde id_parent.
    $id_destinataire_courant = $user_id;
}

// =========================================================
// RÔLES / PERMISSIONS
// =========================================================
$roles_direction = ['PROMOTEUR', 'DG', 'DGA', 'DAF', 'DIRECTEUR_ETUDES'];
$est_direction = in_array($role_nom, $roles_direction, true);
$est_promoteur = ($role_nom === 'PROMOTEUR');
$est_enseignant = ($type_utilisateur === 'enseignant' || $role_nom === 'ENSEIGNANT');
$est_responsable_pedagogique = ($role_nom === 'RESPONSABLE_PEDAGOGIQUE');
$est_parent = ($type_utilisateur === 'parent' || $role_nom === 'PARENT');
$est_personnel = ($type_utilisateur === 'personnel' || in_array($role_nom, ['COMPTABLE', 'GESTIONNAIRE', 'CAISSE', 'AGENT_ENTRETIEN', 'AGENT_SECURITE', 'CANTINIERE', 'SUPERVISEUR'], true));
$est_superviseur = ($role_nom === 'SUPERVISEUR');
$est_directeur_etudes = ($role_nom === 'DIRECTEUR_ETUDES');

$dashboard_url = 'Accueil.php';
switch ($role_nom) {
    case 'PROMOTEUR':
        $dashboard_url = 'admin.php';
        break;
    case 'DG':
    case 'DGA':
        $dashboard_url = 'admin_dg.php';
        break;
    case 'DIRECTEUR_ETUDES':
        $dashboard_url = 'admin_directeur_etudes.php';
        break;
    case 'SURVEILLANT_GENERAL':
        $dashboard_url = 'admin_surveillant.php';
        break;
    case 'DAF':
        $dashboard_url = 'admin_daf.php';
        break;
    case 'COMPTABLE':
    case 'GESTIONNAIRE':
    case 'CAISSE':
        $dashboard_url = 'admin_finances.php';
        break;
    case 'SUPERVISEUR':
        $dashboard_url = 'admin_superviseur.php';
        break;
    case 'RESPONSABLE_PEDAGOGIQUE':
        $dashboard_url = 'admin_responsable_dashboard.php';
        break;
    case 'ENSEIGNANT':
        $dashboard_url = 'admin_enseignant_dashboard.php';
        break;
    case 'AGENT_ENTRETIEN':
    case 'AGENT_SECURITE':
    case 'CANTINIERE':
        $dashboard_url = 'Accueil.php';
        break;
    case 'PARENT':
        $dashboard_url = 'parent_dashboard.php';
        break;
    case 'ELEVE':
        $dashboard_url = 'eleve_dashboard.php';
        break;
    default:
        // Pour le personnel sans rôle spécifique ou autre
        if ($type_utilisateur === 'personnel') {
            $dashboard_url = 'Accueil.php';
        }
        break;
}

// =========================================================
// OUTILS
// =========================================================
function e($value): string {
    return htmlspecialchars((string)$value, ENT_QUOTES, 'UTF-8');
}

function getPersonByType(PDO $pdo, string $type, int $id): ?array {
    switch ($type) {
        case 'utilisateur':
            $stmt = $pdo->prepare("SELECT u.id_utilisateur AS id, u.nom, u.prenom,
                                          u.identifiant, u.actif, r.nom_role
                                   FROM utilisateurs u
                                   LEFT JOIN roles r ON u.id_role = r.id_role
                                   WHERE u.id_utilisateur = ?");
            break;
        case 'enseignant':
            $stmt = $pdo->prepare("SELECT e.id_enseignant AS id, e.nom, e.prenom,
                                          e.matricule AS identifiant, e.actif,
                                          COALESCE(r.nom_role, 'ENSEIGNANT') AS nom_role
                                   FROM enseignants e
                                   LEFT JOIN roles r ON e.id_role = r.id_role
                                   WHERE e.id_enseignant = ?");
            break;
        case 'personnel':
            $stmt = $pdo->prepare("SELECT p.id_personnel AS id, p.nom, p.prenom,
                                          p.matricule AS identifiant, p.actif,
                                          'PERSONNEL' AS nom_role
                                   FROM personnel_administratif p
                                   WHERE p.id_personnel = ?");
            break;
        case 'parent_tuteur':
            $stmt = $pdo->prepare("SELECT pt.id_parent AS id, pt.nom, pt.prenom,
                                          pt.matricule AS identifiant, pt.actif,
                                          'PARENT' AS nom_role
                                   FROM parents_tuteurs pt
                                   WHERE pt.id_parent = ?");
            break;
        default:
            return null;
    }

    $stmt->execute([$id]);
    $person = $stmt->fetch(PDO::FETCH_ASSOC);

    return ($person && (int)$person['actif'] === 1) ? $person : null;
}

function getRecipientFromSender(PDO $pdo, string $senderType, int $senderId): ?array {
    if ($senderType === 'parent_tuteur') {
        $person = getPersonByType($pdo, 'parent_tuteur', $senderId);
        if (!$person) {
            return null;
        }
        return [
            'id' => (int)$person['id'],
            'type' => 'parent_tuteur',
            'nom' => $person['nom'],
            'prenom' => $person['prenom'],
            'identifiant' => $person['identifiant'] ?? '',
            'nom_role' => $person['nom_role'] ?? 'PARENT'
        ];
    }

    $person = getPersonByType($pdo, $senderType, $senderId);
    if (!$person) {
        return null;
    }

    return [
        'id' => (int)$person['id'],
        'type' => $senderType,
        'nom' => $person['nom'],
        'prenom' => $person['prenom'],
        'identifiant' => $person['identifiant'] ?? '',
        'nom_role' => $person['nom_role'] ?? 'UTILISATEUR'
    ];
}

function getDisplayNameForMessageSender(PDO $pdo, string $type, int $id): array {
    if ($type === 'parent_tuteur') {
        $stmt = $pdo->prepare("SELECT pt.id_parent, pt.telephone, pt.nom, pt.prenom
                               FROM parents_tuteurs pt
                               WHERE pt.id_parent = ?");
        $stmt->execute([$id]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        return [
            'nom' => $row['nom'] ?? 'Parent',
            'prenom' => $row['prenom'] ?? '',
            'identifiant' => $row['telephone'] ?? '',
            'role' => 'PARENT'
        ];
    }

    $person = getPersonByType($pdo, $type, $id);
    if (!$person) {
        return ['nom' => 'Utilisateur', 'prenom' => '', 'identifiant' => '', 'role' => 'UTILISATEUR'];
    }

    return [
        'nom' => $person['nom'],
        'prenom' => $person['prenom'],
        'identifiant' => $person['identifiant'] ?? '',
        'role' => $person['nom_role'] ?? 'UTILISATEUR'
    ];
}

// =========================================================
// DESTINATAIRES AUTORISÉS
// =========================================================
$destinataires_autorises = [];
$destinataires_groupes = [];

if ($est_promoteur || $est_direction) {
    $stmt = $pdo->prepare("SELECT u.id_utilisateur, u.nom, u.prenom, u.identifiant,
                                  r.nom_role, 'utilisateur' AS type
                           FROM utilisateurs u
                           JOIN roles r ON u.id_role = r.id_role
                           WHERE u.id_utilisateur != ?
                             AND u.actif = 1
                             AND r.nom_role != 'ELEVE'
                           ORDER BY r.nom_role, u.nom, u.prenom");
    $stmt->execute([$user_id]);
    $destinataires_autorises = $stmt->fetchAll(PDO::FETCH_ASSOC);

    $stmt = $pdo->query("SELECT e.id_enseignant AS id_utilisateur,
                                e.nom, e.prenom, e.matricule AS identifiant,
                                COALESCE(r.nom_role, 'ENSEIGNANT') AS nom_role,
                                'enseignant' AS type
                         FROM enseignants e
                         LEFT JOIN roles r ON e.id_role = r.id_role
                         WHERE e.actif = 1
                         ORDER BY nom_role, e.nom, e.prenom");
    $destinataires_autorises = array_merge($destinataires_autorises, $stmt->fetchAll(PDO::FETCH_ASSOC));

    $stmt = $pdo->query("SELECT p.id_personnel AS id_utilisateur,
                                p.nom, p.prenom, p.matricule AS identifiant,
                                'PERSONNEL' AS nom_role,
                                'personnel' AS type
                         FROM personnel_administratif p
                         WHERE p.actif = 1
                         ORDER BY p.nom, p.prenom");
    $destinataires_autorises = array_merge($destinataires_autorises, $stmt->fetchAll(PDO::FETCH_ASSOC));

    $stmt = $pdo->query("SELECT pt.id_parent AS id_utilisateur,
                                pt.nom, pt.prenom, pt.matricule AS identifiant,
                                'PARENT' AS nom_role,
                                'parent_tuteur' AS type
                         FROM parents_tuteurs pt
                         WHERE pt.actif = 1
                         ORDER BY pt.nom, pt.prenom");
    $destinataires_autorises = array_merge($destinataires_autorises, $stmt->fetchAll(PDO::FETCH_ASSOC));

} elseif ($est_enseignant || $est_responsable_pedagogique || $est_parent || $est_personnel) {
    $placeholders = implode(',', array_fill(0, count($roles_direction), '?'));
    $stmt = $pdo->prepare("SELECT u.id_utilisateur, u.nom, u.prenom, u.identifiant,
                                  r.nom_role, 'utilisateur' AS type
                           FROM utilisateurs u
                           JOIN roles r ON u.id_role = r.id_role
                           WHERE u.actif = 1
                             AND r.nom_role IN ($placeholders)
                           ORDER BY r.nom_role, u.nom, u.prenom");
    $stmt->execute($roles_direction);
    $destinataires_autorises = $stmt->fetchAll(PDO::FETCH_ASSOC);
    
    // Ajouter les enseignants comme destinataires
    $stmt = $pdo->query("SELECT e.id_enseignant AS id_utilisateur,
                                e.nom, e.prenom, e.matricule AS identifiant,
                                COALESCE(r.nom_role, 'ENSEIGNANT') AS nom_role,
                                'enseignant' AS type
                         FROM enseignants e
                         LEFT JOIN roles r ON e.id_role = r.id_role
                         WHERE e.actif = 1
                         ORDER BY nom_role, e.nom, e.prenom");
    $enseignants = $stmt->fetchAll(PDO::FETCH_ASSOC);
    
    // Exclure l'enseignant lui-même de la liste
    if ($est_enseignant) {
        $enseignants = array_filter($enseignants, function($ens) use ($user_id) {
            return $ens['id_utilisateur'] != $user_id;
        });
    }
    $destinataires_autorises = array_merge($destinataires_autorises, array_values($enseignants));
    
    // Ajouter le personnel administratif comme destinataires
    $stmt = $pdo->query("SELECT p.id_personnel AS id_utilisateur,
                                p.nom, p.prenom, p.matricule AS identifiant,
                                'PERSONNEL' AS nom_role,
                                'personnel' AS type
                         FROM personnel_administratif p
                         WHERE p.actif = 1
                         ORDER BY p.nom, p.prenom");
    $personnel = $stmt->fetchAll(PDO::FETCH_ASSOC);
    
    // Exclure le personnel lui-même de la liste
    if ($est_personnel) {
        $personnel = array_filter($personnel, function($pers) use ($user_id) {
            return $pers['id_utilisateur'] != $user_id;
        });
    }
    $destinataires_autorises = array_merge($destinataires_autorises, array_values($personnel));
    
    // Ajouter les parents comme destinataires (pour responsable pédagogique uniquement)
    if ($est_responsable_pedagogique) {
        $stmt = $pdo->query("SELECT pt.id_parent AS id_utilisateur,
                                    pt.nom, pt.prenom, pt.matricule AS identifiant,
                                    'PARENT' AS nom_role,
                                    'parent_tuteur' AS type
                             FROM parents_tuteurs pt
                             WHERE pt.actif = 1
                             ORDER BY pt.nom, pt.prenom");
        $destinataires_autorises = array_merge($destinataires_autorises, $stmt->fetchAll(PDO::FETCH_ASSOC));
    }
}

foreach ($destinataires_autorises as $dest) {
    $role_dest = $dest['nom_role'] ?? 'AUTRE';
    if (!isset($destinataires_groupes[$role_dest])) {
        $destinataires_groupes[$role_dest] = [];
    }
    $destinataires_groupes[$role_dest][] = $dest;
}

// ===== RÉCUPÉRER LES ENFANTS DES PARENTS =====
$parents_details = [];
$stmt = $pdo->query("
    SELECT 
        pt.id_parent,
        GROUP_CONCAT(CONCAT(e.prenom, ' ', e.nom) SEPARATOR ', ') AS enfants
    FROM parents_tuteurs pt
    JOIN eleves_parents ep ON pt.id_parent = ep.id_parent
    JOIN eleves e ON ep.id_eleve = e.id_eleve
    WHERE pt.actif = 1
      AND e.statut = 'ACTIF'
    GROUP BY pt.id_parent
");
while ($row = $stmt->fetch(PDO::FETCH_ASSOC)) {
    $parents_details['parent_' . $row['id_parent']] = $row['enfants'];
}

// =========================================================
// UPLOAD / CSRF
// =========================================================
$upload_dir = 'uploads/messages/';
if (!is_dir($upload_dir)) {
    mkdir($upload_dir, 0755, true);
}

if (empty($_SESSION['csrf_token'])) {
    $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
}

$message = '';
$erreur = '';

// =========================================================
// TRAITEMENT POST
// =========================================================
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $csrf = $_POST['csrf_token'] ?? '';

    if (!hash_equals($_SESSION['csrf_token'], $csrf)) {
        $erreur = 'Session de sécurité invalide. Veuillez actualiser la page.';
    } else {
        $action = $_POST['action'] ?? '';

        // -----------------------------------------------------
        // ENVOI / RÉPONSE
        // -----------------------------------------------------
        if ($action === 'envoyer' || $action === 'repondre') {
            $contenu = trim($_POST['contenu'] ?? '');
            $sujet = trim($_POST['sujet'] ?? '');
            $expediteur = ($_POST['expediteur'] ?? 'DESTINATAIRE') === 'PARENT' ? 'PARENT' : 'DESTINATAIRE';
            $destinataires = [];

            if ($action === 'repondre') {
                $repondre_id_post = (int)($_POST['repondre_id'] ?? 0);

                if ($repondre_id_post <= 0) {
                    $erreur = 'Message de réponse invalide.';
                } else {
                    $stmt = $pdo->prepare("SELECT m.*
                                           FROM messages m
                                           WHERE m.id_message = ?
                                             AND (
                                                (m.id_parent = ? AND m.type_expediteur = ?)
                                                OR
                                                (m.id_destinataire = ? AND m.type_destinataire = ?)
                                             )");
                    $stmt->execute([
                        $repondre_id_post,
                        $user_id,
                        $type_expediteur,
                        $id_destinataire_courant,
                        $type_destinataire_courant
                    ]);
                    $original = $stmt->fetch(PDO::FETCH_ASSOC);

                    if (!$original) {
                        $erreur = 'Vous n\'êtes pas autorisé à répondre à ce message.';
                    } else {
                        $sujet = trim($original['sujet'] ?? '');
                        if ($sujet !== '' && stripos($sujet, 'Re:') !== 0) {
                            $sujet = 'Re: ' . $sujet;
                        } elseif ($sujet === '') {
                            $sujet = 'Réponse';
                        }
                        $recipient = getRecipientFromSender(
                            $pdo,
                            $original['type_expediteur'],
                            (int)$original['id_parent']
                        );

                        if (!$recipient) {
                            $erreur = 'Le destinataire de cette réponse est introuvable ou inactif.';
                        } else {
                            $destinataires[] = $recipient;
                        }
                    }
                }
            } else {
                $tokens = isset($_POST['destinataire_id'])
                    ? array_unique((array)$_POST['destinataire_id'])
                    : [];

                foreach ($tokens as $token) {
                    if (!is_string($token)) {
                        continue;
                    }

                    $parts = explode(':', $token, 2);
                    if (count($parts) !== 2) {
                        continue;
                    }

                    $dest_type = trim($parts[0]);
                    $dest_id = (int)$parts[1];

                    if (!in_array($dest_type, ['utilisateur', 'enseignant', 'personnel', 'parent_tuteur'], true) || $dest_id <= 0) {
                        continue;
                    }

                    $person = getPersonByType($pdo, $dest_type, $dest_id);
                    if (!$person) {
                        $erreur = 'Un ou plusieurs destinataires sont invalides ou inactifs.';
                        break;
                    }

                    $destinataires[] = [
                        'id' => (int)$person['id'],
                        'type' => $dest_type,
                        'nom' => $person['nom'],
                        'prenom' => $person['prenom'],
                        'identifiant' => $person['identifiant'] ?? '',
                        'nom_role' => $person['nom_role'] ?? 'UTILISATEUR'
                    ];
                }

                $uniques = [];
                foreach ($destinataires as $dest) {
                    $key = $dest['type'] . ':' . $dest['id'];
                    $uniques[$key] = $dest;
                }
                $destinataires = array_values($uniques);
            }

            if (empty($erreur) && empty($contenu) && empty($_FILES['fichier']['name'])) {
                $erreur = 'Veuillez écrire un message ou joindre un fichier.';
            }

            if (empty($erreur) && empty($destinataires)) {
                $erreur = 'Veuillez sélectionner au moins un destinataire.';
            }

            if (empty($erreur) && $sujet === '') {
                $erreur = 'Veuillez renseigner un sujet.';
            }

            if (empty($erreur)) {
                foreach ($destinataires as $dest) {
                    if ($dest['type'] === $type_expediteur && (int)$dest['id'] === $user_id) {
                        $erreur = 'Vous ne pouvez pas vous envoyer un message à vous-même.';
                        break;
                    }

                    if ($est_parent && !in_array($dest['nom_role'], $roles_direction, true)) {
                        $erreur = 'Vous ne pouvez envoyer des messages qu\'à la direction.';
                        break;
                    } elseif ($est_enseignant && !in_array($dest['nom_role'], array_merge($roles_direction, ['ENSEIGNANT', 'PERSONNEL']), true)) {
                        $erreur = 'Vous ne pouvez envoyer des messages qu\'à la direction, aux enseignants et au personnel.';
                        break;
                    } elseif ($est_responsable_pedagogique && !in_array($dest['nom_role'], array_merge($roles_direction, ['ENSEIGNANT', 'PERSONNEL', 'PARENT']), true)) {
                        $erreur = 'Vous ne pouvez envoyer des messages qu\'à la direction, aux enseignants, au personnel et aux parents.';
                        break;
                    } elseif ($est_personnel && !in_array($dest['nom_role'], array_merge($roles_direction, ['ENSEIGNANT', 'PERSONNEL']), true)) {
                        $erreur = 'Vous ne pouvez envoyer des messages qu\'à la direction, aux enseignants et au personnel.';
                        break;
                    }
                }
            }

            $nom_fichier = null;
            $chemin_fichier = null;
            $taille_fichier = null;
            $type_fichier = null;

            if (empty($erreur) && isset($_FILES['fichier']) && $_FILES['fichier']['error'] !== UPLOAD_ERR_NO_FILE) {
                $fichier = $_FILES['fichier'];
                $extensions_autorisees = [
                    'pdf', 'doc', 'docx', 'xls', 'xlsx', 'ppt', 'pptx',
                    'jpg', 'jpeg', 'png', 'gif', 'zip', 'rar', 'txt'
                ];
                $mime_autorises = [
                    'application/pdf',
                    'application/msword',
                    'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
                    'application/vnd.ms-excel',
                    'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
                    'application/vnd.ms-powerpoint',
                    'application/vnd.openxmlformats-officedocument.presentationml.presentation',
                    'image/jpeg',
                    'image/png',
                    'image/gif',
                    'application/zip',
                    'application/x-rar-compressed',
                    'application/vnd.rar',
                    'text/plain'
                ];
                $taille_max = 10 * 1024 * 1024;

                if ($fichier['error'] !== UPLOAD_ERR_OK) {
                    $erreur = 'Erreur pendant l\'upload du fichier.';
                } elseif ((int)$fichier['size'] > $taille_max) {
                    $erreur = 'Le fichier est trop volumineux. Taille maximale : 10 Mo.';
                } else {
                    $extension = strtolower(pathinfo($fichier['name'], PATHINFO_EXTENSION));
                    $mime_reel = '';

                    if (class_exists('finfo')) {
                        $finfo = new finfo(FILEINFO_MIME_TYPE);
                        $mime_reel = $finfo->file($fichier['tmp_name']) ?: '';
                    } else {
                        $mime_reel = $fichier['type'] ?? '';
                    }

                    if (!in_array($extension, $extensions_autorisees, true)) {
                        $erreur = 'Type de fichier non autorisé.';
                    } elseif ($mime_reel !== '' && !in_array($mime_reel, $mime_autorises, true)) {
                        $erreur = 'Le contenu réel du fichier ne correspond pas à un type autorisé.';
                    } elseif (!is_uploaded_file($fichier['tmp_name'])) {
                        $erreur = 'Fichier uploadé invalide.';
                    } else {
                        $base = pathinfo($fichier['name'], PATHINFO_FILENAME);
                        $base = preg_replace('/[^a-zA-Z0-9_-]/', '_', $base);
                        $base = trim($base, '_');
                        if ($base === '') {
                            $base = 'fichier';
                        }

                        $nom_fichier = $base . '_' . bin2hex(random_bytes(8)) . '.' . $extension;
                        $chemin_fichier = $upload_dir . $nom_fichier;
                        $taille_fichier = (int)$fichier['size'];
                        $type_fichier = $mime_reel !== '' ? $mime_reel : ($fichier['type'] ?? 'application/octet-stream');

                        if (!move_uploaded_file($fichier['tmp_name'], $chemin_fichier)) {
                            $erreur = 'Erreur lors de l\'enregistrement du fichier.';
                            $nom_fichier = $chemin_fichier = $taille_fichier = $type_fichier = null;
                        }
                    }
                }
            }

            if (empty($erreur)) {
                try {
                    $pdo->beginTransaction();

                    $stmt = $pdo->prepare("INSERT INTO messages
                        (id_parent, type_expediteur, id_destinataire, type_destinataire,
                         sujet, contenu, expediteur, date_envoi, lu,
                         fichier_nom, fichier_chemin, fichier_taille, fichier_type)
                        VALUES (?, ?, ?, ?, ?, ?, ?, NOW(), 0, ?, ?, ?, ?)");

                    foreach ($destinataires as $dest) {
                        $stmt->execute([
                            $id_parent,
                            $type_expediteur,
                            $dest['id'],
                            $dest['type'],
                            $sujet,
                            $contenu,
                            $expediteur,
                            $nom_fichier,
                            $chemin_fichier,
                            $taille_fichier,
                            $type_fichier
                        ]);
                    }

                    $pdo->commit();

                    $nb = count($destinataires);
                    $message = $nb > 1
                        ? 'Message envoyé à ' . $nb . ' destinataires.'
                        : 'Message envoyé avec succès.';

                    header('Location: admin_messagerie.php?vue=envoyes&success=' . urlencode($message));
                    exit;

                } catch (Throwable $ex) {
                    if ($pdo->inTransaction()) {
                        $pdo->rollBack();
                    }
                    if ($chemin_fichier && is_file($chemin_fichier)) {
                        @unlink($chemin_fichier);
                    }
                    $erreur = 'Impossible d\'envoyer le message. Vérifiez la structure de la table messages.';
                }
            }
        }

        // -----------------------------------------------------
        // MARQUER COMME LU
        // -----------------------------------------------------
        elseif ($action === 'marquer_lu') {
            $id = (int)($_POST['id'] ?? 0);
            if ($id > 0) {
                $stmt = $pdo->prepare("UPDATE messages
                                       SET lu = 1
                                       WHERE id_message = ?
                                         AND id_destinataire = ?
                                         AND type_destinataire = ?");
                $stmt->execute([$id, $id_destinataire_courant, $type_destinataire_courant]);
                $message = $stmt->rowCount() > 0 ? 'Message marqué comme lu.' : 'Message introuvable.';
            }
        }

        // -----------------------------------------------------
        // SUPPRESSION DÉFINITIVE
        // -----------------------------------------------------
        elseif ($action === 'supprimer_definitivement') {
            $id = (int)($_POST['id'] ?? 0);

            if ($id > 0) {
                // Vérifier que l'utilisateur a le droit de supprimer ce message
                $stmt = $pdo->prepare("SELECT id_message, fichier_chemin
                                       FROM messages
                                       WHERE id_message = ?
                                         AND (
                                            (id_parent = ? AND type_expediteur = ?)
                                            OR
                                            (id_destinataire = ? AND type_destinataire = ?)
                                         )");
                $stmt->execute([$id, $user_id, $type_expediteur, $id_destinataire_courant, $type_destinataire_courant]);
                $msg = $stmt->fetch(PDO::FETCH_ASSOC);

                if ($msg) {
                    $chemin = $msg['fichier_chemin'];

                    $stmt = $pdo->prepare("DELETE FROM messages WHERE id_message = ?");
                    $stmt->execute([$id]);

                    if ($chemin && is_file($chemin)) {
                        $stmt = $pdo->prepare("SELECT COUNT(*) FROM messages WHERE fichier_chemin = ?");
                        $stmt->execute([$chemin]);
                        if ((int)$stmt->fetchColumn() === 0) {
                            @unlink($chemin);
                        }
                    }

                    $message = 'Message supprimé définitivement.';
                } else {
                    $erreur = 'Vous n\'êtes pas autorisé à supprimer ce message.';
                }
            }
        }

        // -----------------------------------------------------
        // ARCHIVER
        // -----------------------------------------------------
        elseif ($action === 'archiver') {
            $id = (int)($_POST['id'] ?? 0);

            if ($id > 0) {
                // Vérifier que l'utilisateur a le droit d'archiver ce message
                $stmt = $pdo->prepare("SELECT id_message
                                       FROM messages
                                       WHERE id_message = ?
                                         AND (
                                            (id_parent = ? AND type_expediteur = ?)
                                            OR
                                            (id_destinataire = ? AND type_destinataire = ?)
                                         )");
                $stmt->execute([$id, $user_id, $type_expediteur, $id_destinataire_courant, $type_destinataire_courant]);
                $msg = $stmt->fetch(PDO::FETCH_ASSOC);

                if ($msg) {
                    $stmt = $pdo->prepare("UPDATE messages SET archive = 1 WHERE id_message = ?");
                    $stmt->execute([$id]);
                    $message = 'Message archivé.';
                } else {
                    $erreur = 'Vous n\'êtes pas autorisé à archiver ce message.';
                }
            }
        }

        // -----------------------------------------------------
        // RESTAURER (Désarchiver)
        // -----------------------------------------------------
        elseif ($action === 'restaurer') {
            $id = (int)($_POST['id'] ?? 0);

            if ($id > 0) {
                $stmt = $pdo->prepare("SELECT id_message
                                       FROM messages
                                       WHERE id_message = ?
                                         AND (
                                            (id_parent = ? AND type_expediteur = ?)
                                            OR
                                            (id_destinataire = ? AND type_destinataire = ?)
                                         )");
                $stmt->execute([$id, $user_id, $type_expediteur, $id_destinataire_courant, $type_destinataire_courant]);
                $msg = $stmt->fetch(PDO::FETCH_ASSOC);

                if ($msg) {
                    $stmt = $pdo->prepare("UPDATE messages SET archive = 0 WHERE id_message = ?");
                    $stmt->execute([$id]);
                    $message = 'Message restauré.';
                } else {
                    $erreur = 'Vous n\'êtes pas autorisé à restaurer ce message.';
                }
            }
        }
    }
}

// Message de succès après redirection.
if (isset($_GET['success']) && $_GET['success'] !== '') {
    $message = (string)$_GET['success'];
}

// =========================================================
// LECTURE VIA GET
// =========================================================
if (isset($_GET['action']) && $_GET['action'] === 'lire' && isset($_GET['id'])) {
    $id = (int)$_GET['id'];
    $stmt = $pdo->prepare("UPDATE messages
                           SET lu = 1
                           WHERE id_message = ?
                             AND id_destinataire = ?
                             AND type_destinataire = ?");
    $stmt->execute([$id, $id_destinataire_courant, $type_destinataire_courant]);
    header('Location: admin_messagerie.php?vue=message&id=' . $id);
    exit;
}
// =========================================================
// TÉLÉCHARGEMENT SÉCURISÉ (multi-dossiers)
// =========================================================
if (isset($_GET['download'])) {
    $id = (int)$_GET['download'];

    $stmt = $pdo->prepare("SELECT fichier_chemin, fichier_nom, fichier_type
                           FROM messages
                           WHERE id_message = ?
                             AND (
                                (id_parent = ? AND type_expediteur = ?)
                                OR
                                (id_destinataire = ? AND type_destinataire = ?)
                             )");
    $stmt->execute([$id, $user_id, $type_expediteur, $id_destinataire_courant, $type_destinataire_courant]);
    $file = $stmt->fetch(PDO::FETCH_ASSOC);

    if (!$file || empty($file['fichier_chemin'])) {
        http_response_code(404);
        exit('Fichier introuvable.');
    }

    $storedPath = $file['fichier_chemin'];

    // Dossiers autorisés (relatifs à la racine du projet)
    $dossiers_autorises = [
        'uploads/messages/',
        'uploads/rapports/',
        'uploads/',  // fallback général
    ];

    // Normaliser le chemin stocké (supprimer les .., / initiaux, etc.)
    $storedPathNorm = ltrim(str_replace('\\', '/', $storedPath), '/');

    // Sécurité : empêcher toute traversée de répertoire
    if (strpos($storedPathNorm, '..') !== false) {
        error_log('[messagerie download] Tentative de traversée : ' . $storedPath);
        http_response_code(403);
        exit('Accès refusé.');
    }

    // Vérifier que le chemin commence par un des dossiers autorisés
    $autorise = false;
    foreach ($dossiers_autorises as $dossier) {
        if (strpos($storedPathNorm, $dossier) === 0) {
            $autorise = true;
            break;
        }
    }

    if (!$autorise) {
        error_log('[messagerie download] Dossier non autorisé : ' . $storedPath);
        http_response_code(403);
        exit('Accès refusé.');
    }

    // Construire le chemin absolu à partir de __DIR__
    $cheminAbsolu = __DIR__ . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $storedPathNorm);

    // Vérifier que le fichier existe réellement
    if (!is_file($cheminAbsolu)) {
        error_log('[messagerie download] Fichier introuvable : ' . $cheminAbsolu);
        http_response_code(404);
        exit('Fichier introuvable sur le serveur.');
    }

    // Vérification finale : le fichier doit être sous __DIR__/uploads/
    $realFile = realpath($cheminAbsolu);
    $baseUploads = realpath(__DIR__ . DIRECTORY_SEPARATOR . 'uploads');

    if ($realFile === false || $baseUploads === false) {
        http_response_code(404);
        exit('Fichier introuvable.');
    }

    $realFileNorm = str_replace('\\', '/', $realFile);
    $baseUploadsNorm = rtrim(str_replace('\\', '/', $baseUploads), '/') . '/';

    if (strpos($realFileNorm, $baseUploadsNorm) !== 0) {
        error_log('[messagerie download] Hors dossier uploads : ' . $realFile);
        http_response_code(403);
        exit('Accès refusé.');
    }

    // Nettoyage des buffers
    while (ob_get_level() > 0) {
        ob_end_clean();
    }

    $downloadName = basename($file['fichier_nom'] ?: $realFile);
    $mime = $file['fichier_type'] ?: 'application/octet-stream';

    header('Content-Type: ' . $mime);
    header('Content-Disposition: attachment; filename="' . str_replace('"', '', $downloadName) . '"');
    header('Content-Length: ' . filesize($realFile));
    header('X-Content-Type-Options: nosniff');
    header('Cache-Control: private, max-age=0, must-revalidate');
    header('Pragma: public');

    readfile($realFile);
    exit;
}
// =========================================================
// RÉCUPÉRATION DES VUES
// =========================================================
$vue = $_GET['vue'] ?? 'inbox';
$messages = [];
$conversation = [];
$detail_message = null;
$titre_page = 'Boîte de réception';

// Boîte de réception (non archivés)
if ($vue === 'inbox') {
    $stmt = $pdo->prepare("SELECT m.*,
                                  CASE
                                      WHEN m.type_expediteur = 'utilisateur' THEN u.nom
                                      WHEN m.type_expediteur = 'enseignant' THEN e.nom
                                      WHEN m.type_expediteur = 'personnel' THEN p.nom
                                      WHEN m.type_expediteur = 'parent_tuteur' THEN pt.nom
                                  END AS parent_nom,
                                  CASE
                                      WHEN m.type_expediteur = 'utilisateur' THEN u.prenom
                                      WHEN m.type_expediteur = 'enseignant' THEN e.prenom
                                      WHEN m.type_expediteur = 'personnel' THEN p.prenom
                                      WHEN m.type_expediteur = 'parent_tuteur' THEN pt.prenom
                                  END AS parent_prenom,
                                  CASE
                                      WHEN m.type_expediteur = 'utilisateur' THEN r.nom_role
                                      WHEN m.type_expediteur = 'enseignant' THEN 'ENSEIGNANT'
                                      WHEN m.type_expediteur = 'personnel' THEN 'PERSONNEL'
                                      WHEN m.type_expediteur = 'parent_tuteur' THEN 'PARENT'
                                  END AS parent_role,
                                  CASE
                                      WHEN m.type_expediteur = 'utilisateur' THEN u.identifiant
                                      WHEN m.type_expediteur = 'enseignant' THEN e.matricule
                                      WHEN m.type_expediteur = 'personnel' THEN p.matricule
                                      WHEN m.type_expediteur = 'parent_tuteur' THEN pt.telephone
                                  END AS parent_identifiant
                           FROM messages m
                           LEFT JOIN utilisateurs u
                                  ON m.type_expediteur = 'utilisateur'
                                 AND m.id_parent = u.id_utilisateur
                           LEFT JOIN enseignants e
                                  ON m.type_expediteur = 'enseignant'
                                 AND m.id_parent = e.id_enseignant
                           LEFT JOIN personnel_administratif p
                                  ON m.type_expediteur = 'personnel'
                                 AND m.id_parent = p.id_personnel
                           LEFT JOIN parents_tuteurs pt
                                  ON m.type_expediteur = 'parent_tuteur'
                                 AND m.id_parent = pt.id_parent
                           LEFT JOIN roles r ON u.id_role = r.id_role
                           WHERE m.id_destinataire = ?
                             AND m.type_destinataire = ?
                             AND (m.archive IS NULL OR m.archive = 0)
                           ORDER BY m.date_envoi DESC");
    $stmt->execute([$id_destinataire_courant, $type_destinataire_courant]);
    $messages = $stmt->fetchAll(PDO::FETCH_ASSOC);
    $titre_page = 'Boîte de réception';

} elseif ($vue === 'envoyes') {
    $stmt = $pdo->prepare("SELECT m.*,
                                  CASE
                                      WHEN m.type_destinataire = 'utilisateur' THEN u2.nom
                                      WHEN m.type_destinataire = 'enseignant' THEN e2.nom
                                      WHEN m.type_destinataire = 'personnel' THEN p2.nom
                                      WHEN m.type_destinataire = 'parent_tuteur' THEN pt2.nom
                                  END AS destinataire_nom,
                                  CASE
                                      WHEN m.type_destinataire = 'utilisateur' THEN u2.prenom
                                      WHEN m.type_destinataire = 'enseignant' THEN e2.prenom
                                      WHEN m.type_destinataire = 'personnel' THEN p2.prenom
                                      WHEN m.type_destinataire = 'parent_tuteur' THEN pt2.prenom
                                  END AS destinataire_prenom,
                                  CASE
                                      WHEN m.type_destinataire = 'utilisateur' THEN r2.nom_role
                                      WHEN m.type_destinataire = 'enseignant' THEN 'ENSEIGNANT'
                                      WHEN m.type_destinataire = 'personnel' THEN 'PERSONNEL'
                                      WHEN m.type_destinataire = 'parent_tuteur' THEN 'PARENT'
                                  END AS destinataire_role
                           FROM messages m
                           LEFT JOIN utilisateurs u2
                                  ON m.type_destinataire = 'utilisateur'
                                 AND m.id_destinataire = u2.id_utilisateur
                           LEFT JOIN enseignants e2
                                  ON m.type_destinataire = 'enseignant'
                                 AND m.id_destinataire = e2.id_enseignant
                           LEFT JOIN personnel_administratif p2
                                  ON m.type_destinataire = 'personnel'
                                 AND m.id_destinataire = p2.id_personnel
                           LEFT JOIN parents_tuteurs pt2
                                  ON m.type_destinataire = 'parent_tuteur'
                                 AND m.id_destinataire = pt2.id_parent
                           LEFT JOIN roles r2
                                  ON u2.id_role = r2.id_role
                           WHERE m.id_parent = ?
                             AND m.type_expediteur = ?
                             AND (m.archive IS NULL OR m.archive = 0)
                           ORDER BY m.date_envoi DESC");
    $stmt->execute([$user_id, $type_expediteur]);
    $messages = $stmt->fetchAll(PDO::FETCH_ASSOC);
    $titre_page = 'Messages envoyés';

} elseif ($vue === 'archives') {
    $stmt = $pdo->prepare("SELECT m.*,
                                  CASE
                                      WHEN m.type_expediteur = 'utilisateur' THEN u.nom
                                      WHEN m.type_expediteur = 'enseignant' THEN e.nom
                                      WHEN m.type_expediteur = 'personnel' THEN p.nom
                                      WHEN m.type_expediteur = 'parent_tuteur' THEN pt.nom
                                  END AS parent_nom,
                                  CASE
                                      WHEN m.type_expediteur = 'utilisateur' THEN u.prenom
                                      WHEN m.type_expediteur = 'enseignant' THEN e.prenom
                                      WHEN m.type_expediteur = 'personnel' THEN p.prenom
                                      WHEN m.type_expediteur = 'parent_tuteur' THEN pt.prenom
                                  END AS parent_prenom,
                                  CASE
                                      WHEN m.type_expediteur = 'utilisateur' THEN r.nom_role
                                      WHEN m.type_expediteur = 'enseignant' THEN 'ENSEIGNANT'
                                      WHEN m.type_expediteur = 'personnel' THEN 'PERSONNEL'
                                      WHEN m.type_expediteur = 'parent_tuteur' THEN 'PARENT'
                                  END AS parent_role
                           FROM messages m
                           LEFT JOIN utilisateurs u
                                  ON m.type_expediteur = 'utilisateur'
                                 AND m.id_parent = u.id_utilisateur
                           LEFT JOIN enseignants e
                                  ON m.type_expediteur = 'enseignant'
                                 AND m.id_parent = e.id_enseignant
                           LEFT JOIN personnel_administratif p
                                  ON m.type_expediteur = 'personnel'
                                 AND m.id_parent = p.id_personnel
                           LEFT JOIN parents_tuteurs pt
                                  ON m.type_expediteur = 'parent_tuteur'
                                 AND m.id_parent = pt.id_parent
                           LEFT JOIN roles r ON u.id_role = r.id_role
                           WHERE m.id_destinataire = ?
                             AND m.type_destinataire = ?
                             AND m.archive = 1
                           ORDER BY m.date_envoi DESC");
    $stmt->execute([$id_destinataire_courant, $type_destinataire_courant]);
    $messages = $stmt->fetchAll(PDO::FETCH_ASSOC);
    $titre_page = 'Archives';

} elseif ($vue === 'message' && isset($_GET['id'])) {
    $id = (int)$_GET['id'];

    $stmt = $pdo->prepare("SELECT m.*,
                                  CASE
                                      WHEN m.type_expediteur = 'utilisateur' THEN u.nom
                                      WHEN m.type_expediteur = 'enseignant' THEN e.nom
                                      WHEN m.type_expediteur = 'personnel' THEN p.nom
                                      WHEN m.type_expediteur = 'parent_tuteur' THEN pt.nom
                                  END AS parent_nom,
                                  CASE
                                      WHEN m.type_expediteur = 'utilisateur' THEN u.prenom
                                      WHEN m.type_expediteur = 'enseignant' THEN e.prenom
                                      WHEN m.type_expediteur = 'personnel' THEN p.prenom
                                      WHEN m.type_expediteur = 'parent_tuteur' THEN pt.prenom
                                  END AS parent_prenom,
                                  CASE
                                      WHEN m.type_expediteur = 'utilisateur' THEN r1.nom_role
                                      WHEN m.type_expediteur = 'enseignant' THEN 'ENSEIGNANT'
                                      WHEN m.type_expediteur = 'personnel' THEN 'PERSONNEL'
                                      WHEN m.type_expediteur = 'parent_tuteur' THEN 'PARENT'
                                  END AS parent_role,
                                  CASE
                                      WHEN m.type_destinataire = 'utilisateur' THEN u2.nom
                                      WHEN m.type_destinataire = 'enseignant' THEN e2.nom
                                      WHEN m.type_destinataire = 'personnel' THEN p2.nom
                                      WHEN m.type_destinataire = 'parent_tuteur' THEN pt2.nom
                                  END AS destinataire_nom,
                                  CASE
                                      WHEN m.type_destinataire = 'utilisateur' THEN u2.prenom
                                      WHEN m.type_destinataire = 'enseignant' THEN e2.prenom
                                      WHEN m.type_destinataire = 'personnel' THEN p2.prenom
                                      WHEN m.type_destinataire = 'parent_tuteur' THEN pt2.prenom
                                  END AS destinataire_prenom,
                                  CASE
                                      WHEN m.type_destinataire = 'utilisateur' THEN r2.nom_role
                                      WHEN m.type_destinataire = 'enseignant' THEN 'ENSEIGNANT'
                                      WHEN m.type_destinataire = 'personnel' THEN 'PERSONNEL'
                                      WHEN m.type_destinataire = 'parent_tuteur' THEN 'PARENT'
                                  END AS destinataire_role
                           FROM messages m
                           LEFT JOIN utilisateurs u
                                  ON m.type_expediteur = 'utilisateur'
                                 AND m.id_parent = u.id_utilisateur
                           LEFT JOIN enseignants e
                                  ON m.type_expediteur = 'enseignant'
                                 AND m.id_parent = e.id_enseignant
                           LEFT JOIN personnel_administratif p
                                  ON m.type_expediteur = 'personnel'
                                 AND m.id_parent = p.id_personnel
                           LEFT JOIN parents_tuteurs pt
                                  ON m.type_expediteur = 'parent_tuteur'
                                 AND m.id_parent = pt.id_parent
                           LEFT JOIN utilisateurs u2
                                  ON m.type_destinataire = 'utilisateur'
                                 AND m.id_destinataire = u2.id_utilisateur
                           LEFT JOIN enseignants e2
                                  ON m.type_destinataire = 'enseignant'
                                 AND m.id_destinataire = e2.id_enseignant
                           LEFT JOIN personnel_administratif p2
                                  ON m.type_destinataire = 'personnel'
                                 AND m.id_destinataire = p2.id_personnel
                           LEFT JOIN parents_tuteurs pt2
                                  ON m.type_destinataire = 'parent_tuteur'
                                 AND m.id_destinataire = pt2.id_parent
                           LEFT JOIN roles r1 ON u.id_role = r1.id_role
                           LEFT JOIN roles r2 ON u2.id_role = r2.id_role
                           WHERE m.id_message = ?
                             AND (
                                (m.id_parent = ? AND m.type_expediteur = ?)
                                OR
                                (m.id_destinataire = ? AND m.type_destinataire = ?)
                             )");
    $stmt->execute([$id, $user_id, $type_expediteur, $id_destinataire_courant, $type_destinataire_courant]);
    $detail_message = $stmt->fetch(PDO::FETCH_ASSOC);

    if (!$detail_message) {
        header('Location: admin_messagerie.php');
        exit;
    }

    if ((int)$detail_message['id_destinataire'] === $user_id
        && $detail_message['type_destinataire'] === $type_destinataire_courant
        && !(int)$detail_message['lu']) {
        $stmt = $pdo->prepare("UPDATE messages
                               SET lu = 1
                               WHERE id_message = ?
                                 AND id_destinataire = ?
                                 AND type_destinataire = ?");
        $stmt->execute([$id, $id_destinataire_courant, $type_destinataire_courant]);
        $detail_message['lu'] = 1;
    }

    if ((int)$detail_message['id_parent'] === $user_id
        && $detail_message['type_expediteur'] === $type_expediteur) {
        $correspondant = getRecipientFromSender(
            $pdo,
            $detail_message['type_destinataire'],
            (int)$detail_message['id_destinataire']
        );
    } else {
        $correspondant = getRecipientFromSender(
            $pdo,
            $detail_message['type_expediteur'],
            (int)$detail_message['id_parent']
        );
    }

    $conversation = [];

    if ($correspondant) {
        $otherId = (int)$correspondant['id'];
        $otherType = $correspondant['type'];

        if ($otherType === 'utilisateur' || $otherType === 'parent_tuteur') {
            $stmt = $pdo->prepare("SELECT m.*,
                                          CASE
                                              WHEN m.type_expediteur = 'utilisateur' THEN u.nom
                                              WHEN m.type_expediteur = 'enseignant' THEN e.nom
                                              WHEN m.type_expediteur = 'personnel' THEN p.nom
                                              WHEN m.type_expediteur = 'parent_tuteur' THEN pt.nom
                                          END AS parent_nom,
                                          CASE
                                              WHEN m.type_expediteur = 'utilisateur' THEN u.prenom
                                              WHEN m.type_expediteur = 'enseignant' THEN e.prenom
                                              WHEN m.type_expediteur = 'personnel' THEN p.prenom
                                              WHEN m.type_expediteur = 'parent_tuteur' THEN pt.prenom
                                          END AS parent_prenom
                                   FROM messages m
                                   LEFT JOIN utilisateurs u
                                          ON m.type_expediteur = 'utilisateur'
                                         AND m.id_parent = u.id_utilisateur
                                   LEFT JOIN enseignants e
                                          ON m.type_expediteur = 'enseignant'
                                         AND m.id_parent = e.id_enseignant
                                   LEFT JOIN personnel_administratif p
                                          ON m.type_expediteur = 'personnel'
                                         AND m.id_parent = p.id_personnel
                                   LEFT JOIN parents_tuteurs pt
                                          ON m.type_expediteur = 'parent_tuteur'
                                         AND m.id_parent = pt.id_parent
                                   WHERE
                                      (m.id_parent = ? AND m.type_expediteur = ?
                                       AND m.id_destinataire = ? AND m.type_destinataire = ?)
                                      OR
                                      (m.id_parent = ? AND m.type_expediteur = ?
                                       AND m.id_destinataire = ? AND m.type_destinataire = ?)
                                   ORDER BY m.date_envoi ASC");
            $stmt->execute([
                $user_id, $type_expediteur, $otherId, $otherType,
                $otherId, $otherType, $id_destinataire_courant, $type_destinataire_courant
            ]);
            $conversation = $stmt->fetchAll(PDO::FETCH_ASSOC);
        } else {
            $stmt = $pdo->prepare("SELECT m.*,
                                          CASE
                                              WHEN m.type_expediteur = 'utilisateur' THEN u.nom
                                              WHEN m.type_expediteur = 'enseignant' THEN e.nom
                                              WHEN m.type_expediteur = 'personnel' THEN p.nom
                                              WHEN m.type_expediteur = 'parent_tuteur' THEN pt.nom
                                          END AS parent_nom,
                                          CASE
                                              WHEN m.type_expediteur = 'utilisateur' THEN u.prenom
                                              WHEN m.type_expediteur = 'enseignant' THEN e.prenom
                                              WHEN m.type_expediteur = 'personnel' THEN p.prenom
                                              WHEN m.type_expediteur = 'parent_tuteur' THEN pt.prenom
                                          END AS parent_prenom
                                   FROM messages m
                                   LEFT JOIN utilisateurs u
                                          ON m.type_expediteur = 'utilisateur'
                                         AND m.id_parent = u.id_utilisateur
                                   LEFT JOIN enseignants e
                                          ON m.type_expediteur = 'enseignant'
                                         AND m.id_parent = e.id_enseignant
                                   LEFT JOIN personnel_administratif p
                                          ON m.type_expediteur = 'personnel'
                                         AND m.id_parent = p.id_personnel
                                   LEFT JOIN parents_tuteurs pt
                                          ON m.type_expediteur = 'parent_tuteur'
                                         AND m.id_parent = pt.id_parent
                                   WHERE
                                      (m.id_parent = ? AND m.type_expediteur = ?
                                       AND m.id_destinataire = ? AND m.type_destinataire = ?)
                                      OR
                                      (m.id_parent = ? AND m.type_expediteur = ?
                                       AND m.id_destinataire = ? AND m.type_destinataire = ?)
                                   ORDER BY m.date_envoi ASC");
            $stmt->execute([
                $user_id, $type_expediteur, $otherId, $otherType,
                $otherId, $otherType, $id_destinataire_courant, $type_destinataire_courant
            ]);
            $conversation = $stmt->fetchAll(PDO::FETCH_ASSOC);
        }
    }
}

// =========================================================
// STATISTIQUES
// =========================================================
$stmt = $pdo->prepare("SELECT COUNT(*) FROM messages
                       WHERE id_destinataire = ?
                         AND type_destinataire = ?
                         AND lu = 0
                         AND (archive IS NULL OR archive = 0)");
$stmt->execute([$id_destinataire_courant, $type_destinataire_courant]);
$non_lus = (int)$stmt->fetchColumn();

$stmt = $pdo->prepare("SELECT COUNT(*) FROM messages
                       WHERE id_destinataire = ?
                         AND type_destinataire = ?
                         AND (archive IS NULL OR archive = 0)");
$stmt->execute([$id_destinataire_courant, $type_destinataire_courant]);
$total_recus = (int)$stmt->fetchColumn();

$stmt = $pdo->prepare("SELECT COUNT(*) FROM messages
                       WHERE id_parent = ?
                         AND type_expediteur = ?
                         AND (archive IS NULL OR archive = 0)");
$stmt->execute([$user_id, $type_expediteur]);
$total_envoyes = (int)$stmt->fetchColumn();

$stmt = $pdo->prepare("SELECT COUNT(*) FROM messages
                       WHERE id_destinataire = ?
                         AND type_destinataire = ?
                         AND archive = 1");
$stmt->execute([$id_destinataire_courant, $type_destinataire_courant]);
$total_archives = (int)$stmt->fetchColumn();

// =========================================================
// PRÉPARER UNE RÉPONSE
// =========================================================
$repondre_id = isset($_GET['repondre']) ? (int)$_GET['repondre'] : 0;
$repondre_message = null;

if ($repondre_id > 0) {
    $stmt = $pdo->prepare("SELECT m.*
                           FROM messages m
                           WHERE m.id_message = ?
                             AND (
                                (m.id_destinataire = ? AND m.type_destinataire = ?)
                                OR
                                (m.id_parent = ? AND m.type_expediteur = ?)
                             )");
    $stmt->execute([
        $repondre_id,
        $id_destinataire_courant,
        $type_destinataire_courant,
        $user_id,
        $type_expediteur
    ]);
    $repondre_message = $stmt->fetch(PDO::FETCH_ASSOC);

    if ($repondre_message) {
        $senderInfo = getDisplayNameForMessageSender(
            $pdo,
            $repondre_message['type_expediteur'],
            (int)$repondre_message['id_parent']
        );
        $repondre_message['nom'] = $senderInfo['nom'];
        $repondre_message['prenom'] = $senderInfo['prenom'];
    }
}

// =========================================================
// FONCTIONS D'AFFICHAGE
// =========================================================
function formatFileSize($bytes): string {
    $bytes = (int)$bytes;
    if ($bytes >= 1048576) return number_format($bytes / 1048576, 2) . ' Mo';
    if ($bytes >= 1024) return number_format($bytes / 1024, 2) . ' Ko';
    return $bytes . ' o';
}

function getFileIcon($type): string {
    $type = strtolower((string)$type);
    if (strpos($type, 'pdf') !== false) return 'fa-file-pdf text-danger';
    if (strpos($type, 'word') !== false || strpos($type, 'document') !== false) return 'fa-file-word text-primary';
    if (strpos($type, 'excel') !== false || strpos($type, 'spreadsheet') !== false) return 'fa-file-excel text-success';
    if (strpos($type, 'powerpoint') !== false || strpos($type, 'presentation') !== false) return 'fa-file-powerpoint text-danger';
    if (strpos($type, 'image') !== false) return 'fa-file-image text-warning';
    if (strpos($type, 'zip') !== false || strpos($type, 'compressed') !== false || strpos($type, 'rar') !== false) return 'fa-file-archive text-secondary';
    return 'fa-file text-muted';
}

function timeAgo($datetime): string {
    $timestamp = strtotime($datetime);
    if (!$timestamp) return '';
    $diff = time() - $timestamp;
    if ($diff < 60) return 'À l\'instant';
    if ($diff < 3600) return floor($diff / 60) . ' min';
    if ($diff < 86400) return floor($diff / 3600) . ' h';
    if ($diff < 604800) return floor($diff / 86400) . ' j';
    return date('d/m/Y', $timestamp);
}
?>
<!DOCTYPE html>
<html lang="fr">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Messagerie - Centre Scolaire Henri Asnath</title>

    <!-- ===== BOOTSTRAP 5 ===== -->
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet">

    <!-- ===== FONT AWESOME ===== -->
    <link href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.5.1/css/all.min.css" rel="stylesheet">

    <!-- ===== GOOGLE FONTS ===== -->
    <link href="https://fonts.googleapis.com/css2?family=Playfair+Display:wght@700;900&family=Inter:wght@300;400;500;600;700;800&display=swap" rel="stylesheet">
</head>
<body style="font-family: 'Inter', sans-serif; background: #F1F5F9; color: #1e293b;">

<!-- ===== NAVBAR ===== -->
<nav class="navbar mb-4 py-3" style="background: linear-gradient(135deg, #0A2540 0%, #051A2E 100%); border-bottom: 2px solid #D4AF37;">
    <div class="container-fluid px-3 px-lg-4">
        <a class="navbar-brand d-flex align-items-center gap-2 fw-semibold mb-0 text-white"
           href="<?= e($dashboard_url) ?>" style="font-size: 0.95rem;">
            <i class="fas fa-arrow-left" style="color: #D4AF37;"></i>
            <span class="d-none d-sm-inline">Retour au tableau de bord</span>
            <span class="d-inline d-sm-none">Retour</span>
        </a>
        <div class="d-flex align-items-center gap-2 px-3 py-1 rounded-pill"
             style="background: rgba(255,255,255,0.08); border: 1px solid rgba(212, 175, 55, 0.3);">
            <div class="d-flex align-items-center justify-content-center rounded-circle fw-bold"
                 style="width: 28px; height: 28px; background: rgba(212, 175, 55, 0.2); color: #D4AF37; font-size: 0.75rem;">
                <?= e(strtoupper(substr($user['prenom'] ?? 'U', 0, 1) . substr($user['nom'] ?? 'U', 0, 1))) ?>
            </div>
            <span class="text-white d-none d-md-inline" style="font-size: 0.85rem;">
                <?= e(($user['prenom'] ?? '') . ' ' . ($user['nom'] ?? '')) ?>
            </span>
        </div>
    </div>
</nav>

<main class="container pb-5">

    <!-- ===== ALERTES ===== -->
    <?php if (!empty($message)): ?>
        <div class="alert border-0 rounded-3 d-flex align-items-center mb-3"
             style="background: #DCFCE7; color: #166534; border-left: 4px solid #10B981 !important;">
            <i class="fas fa-check-circle me-2"></i>
            <span class="small fw-medium flex-grow-1"><?= e($message) ?></span>
            <button type="button" class="btn-close" data-bs-dismiss="alert"></button>
        </div>
    <?php endif; ?>
    <?php if (!empty($erreur)): ?>
        <div class="alert border-0 rounded-3 d-flex align-items-center mb-3"
             style="background: #FEE2E2; color: #991B1B; border-left: 4px solid #DC2626 !important;">
            <i class="fas fa-exclamation-circle me-2"></i>
            <span class="small fw-medium flex-grow-1"><?= e($erreur) ?></span>
            <button type="button" class="btn-close" data-bs-dismiss="alert"></button>
        </div>
    <?php endif; ?>

    <!-- ===== EN-TÊTE ===== -->
    <div class="d-flex justify-content-between align-items-center flex-wrap gap-3 mb-4">
        <div>
            <h1 class="h3 mb-1 fw-black" style="font-family: 'Playfair Display', serif; color: #0A2540;">
                <i class="fas fa-envelope me-2" style="color: #D4AF37;"></i>Messagerie
            </h1>
            <p class="text-secondary mb-0 small">
                <strong style="color: #0A2540;"><?= $non_lus ?></strong> message(s) non lu(s)
                <span class="mx-2 text-secondary">·</span>
                <strong style="color: #0A2540;"><?= $total_archives ?></strong> archive(s)
            </p>
        </div>

        <div class="btn-group flex-wrap">
            <a class="btn btn-sm fw-semibold rounded-start-pill px-3 py-2"
               href="admin_messagerie.php?vue=inbox"
               style="<?= $vue === 'inbox'
                    ? 'background: #0A2540; color: white; border: 1.5px solid #0A2540; box-shadow: 0 6px 20px rgba(10, 37, 64, 0.25);'
                    : 'background: white; color: #0A2540; border: 1.5px solid rgba(10, 37, 64, 0.15);' ?>">
                <i class="fas fa-inbox me-1"></i> Réception
            </a>
            <a class="btn btn-sm fw-semibold px-3 py-2"
               href="admin_messagerie.php?vue=envoyes"
               style="<?= $vue === 'envoyes'
                    ? 'background: #0A2540; color: white; border: 1.5px solid #0A2540; box-shadow: 0 6px 20px rgba(10, 37, 64, 0.25);'
                    : 'background: white; color: #0A2540; border: 1.5px solid rgba(10, 37, 64, 0.15);' ?>">
                <i class="fas fa-paper-plane me-1"></i> Envoyés
            </a>
            <a class="btn btn-sm fw-semibold rounded-end-pill px-3 py-2"
               href="admin_messagerie.php?vue=archives"
               style="<?= $vue === 'archives'
                    ? 'background: #64748B; color: white; border: 1.5px solid #64748B;'
                    : 'background: white; color: #64748B; border: 1.5px solid #E2E8F0;' ?>">
                <i class="fas fa-archive me-1"></i> Archives
            </a>
        </div>
    </div>

    <div class="row g-4">

        <!-- ===== COLONNE LISTE / DÉTAIL ===== -->
        <div class="col-lg-8">
            <section class="card border-0 rounded-4 shadow-sm overflow-hidden">
                <div class="card-header bg-white d-flex justify-content-between align-items-center py-3 px-4 border-bottom" style="border-color: #F1F5F9 !important;">
                    <strong style="color: #0A2540; font-size: 0.95rem;">
                        <i class="fas fa-list me-2" style="color: #D4AF37;"></i><?= e($titre_page) ?>
                    </strong>
                    <span class="badge rounded-pill fw-semibold" style="background: rgba(10, 37, 64, 0.08); color: #0A2540;">
                        <?= count($messages) ?>
                    </span>
                </div>
                <div class="card-body p-4">

                <?php if ($detail_message): ?>

                    <a href="admin_messagerie.php?<?= $vue === 'archives' ? 'vue=archives' : 'vue=inbox' ?>"
                       class="btn btn-sm rounded-3 mb-3 fw-semibold"
                       style="background: white; border: 1.5px solid #E2E8F0; color: #0A2540;">
                        <i class="fas fa-arrow-left me-1"></i>Retour
                    </a>

                    <?php if ((int)$detail_message['archive'] === 1): ?>
                        <span class="badge rounded-pill mb-2 fw-semibold"
                              style="background: #64748B; color: white; padding: 5px 12px;">
                            <i class="fas fa-archive me-1"></i> Archivé
                        </span>
                    <?php endif; ?>

                    <h2 class="fw-black mb-2" style="font-family: 'Playfair Display', serif; color: #0A2540; font-size: 1.35rem;">
                        <?= e($detail_message['sujet'] ?? 'Message') ?>
                    </h2>
                    <p class="small mb-3" style="color: #64748B;">
                        De <strong style="color: #0A2540;"><?= e(($detail_message['parent_prenom'] ?? '') . ' ' . ($detail_message['parent_nom'] ?? '')) ?></strong>
                        <span class="mx-1">·</span>
                        <?= e($detail_message['date_envoi'] ?? '') ?>
                    </p>

                    <div class="rounded-3 p-3 mb-3"
                         style="white-space: pre-wrap; background: #F8FAFC; border: 1px solid #F1F5F9; color: #334155; font-size: 0.92rem; line-height: 1.7; min-height: 160px;">
                        <?= e($detail_message['contenu'] ?? '') ?>
                    </div>

                    <?php if (!empty($detail_message['fichier_chemin'])): ?>
                        <a class="btn btn-sm rounded-3 mb-3 fw-medium d-inline-flex align-items-center gap-2"
                           href="admin_messagerie.php?download=<?= (int)$detail_message['id_message'] ?>"
                           style="background: #F8FAFC; border: 1px solid #E2E8F0; color: #0A2540; padding: 8px 16px;">
                            <i class="fas fa-paperclip" style="color: #D4AF37;"></i>
                            <?= e($detail_message['fichier_nom'] ?? 'Pièce jointe') ?>
                            <small class="text-secondary">(<?= formatFileSize($detail_message['fichier_taille'] ?? 0) ?>)</small>
                        </a>
                    <?php endif; ?>

                    <div class="d-flex flex-wrap gap-2">
                        <a class="btn rounded-pill fw-semibold px-4"
                           href="admin_messagerie.php?repondre=<?= (int)$detail_message['id_message'] ?>"
                           style="background: #0A2540; color: white; border: none; padding: 8px 22px;">
                            <i class="fas fa-reply me-1" style="color: #D4AF37;"></i>Répondre
                        </a>

                        <?php if ((int)$detail_message['archive'] === 0): ?>
                            <form method="post" class="d-inline">
                                <input type="hidden" name="csrf_token" value="<?= e($_SESSION['csrf_token']) ?>">
                                <input type="hidden" name="action" value="archiver">
                                <input type="hidden" name="id" value="<?= (int)$detail_message['id_message'] ?>">
                                <button type="submit" class="btn rounded-pill fw-semibold px-4"
                                        style="background: #FEF3C7; color: #92400E; border: none; padding: 8px 22px;">
                                    <i class="fas fa-archive me-1"></i>Archiver
                                </button>
                            </form>
                        <?php else: ?>
                            <form method="post" class="d-inline">
                                <input type="hidden" name="csrf_token" value="<?= e($_SESSION['csrf_token']) ?>">
                                <input type="hidden" name="action" value="restaurer">
                                <input type="hidden" name="id" value="<?= (int)$detail_message['id_message'] ?>">
                                <button type="submit" class="btn rounded-pill fw-semibold px-4"
                                        style="background: #DBEAFE; color: #1E40AF; border: none; padding: 8px 22px;">
                                    <i class="fas fa-undo me-1"></i>Restaurer
                                </button>
                            </form>
                        <?php endif; ?>

                        <form method="post" class="d-inline"
                              onsubmit="return confirm('Supprimer définitivement ce message ? Cette action est irréversible.')">
                            <input type="hidden" name="csrf_token" value="<?= e($_SESSION['csrf_token']) ?>">
                            <input type="hidden" name="action" value="supprimer_definitivement">
                            <input type="hidden" name="id" value="<?= (int)$detail_message['id_message'] ?>">
                            <button type="submit" class="btn rounded-pill fw-semibold px-4"
                                    style="background: #FEE2E2; color: #DC2626; border: none; padding: 8px 22px;">
                                <i class="fas fa-trash me-1"></i>Supprimer
                            </button>
                        </form>
                    </div>

                    <?php if (isset($conversation) && count($conversation) > 0): ?>
                        <div class="mt-4 pt-3 border-top">
                            <h6 class="fw-bold mb-3 small text-uppercase" style="color: #64748B; letter-spacing: 0.05em;">
                                <i class="fas fa-comments me-1" style="color: #D4AF37;"></i> Conversation
                            </h6>
                            <?php foreach($conversation as $conv):
                                $isSelf = ((int)$conv['id_parent'] === (int)$_SESSION['user_id']);
                            ?>
                                <div class="p-3 mb-2 rounded-3"
                                     style="background: <?= $isSelf ? 'rgba(10, 37, 64, 0.06)' : '#F8FAFC' ?>;
                                            border-left: 3px solid <?= $isSelf ? '#0A2540' : '#D4AF37' ?>;">
                                    <div class="d-flex justify-content-between align-items-center mb-1">
                                        <strong style="color: #0A2540; font-size: 0.78rem;">
                                            <?= e(($conv['parent_prenom'] ?? '') . ' ' . ($conv['parent_nom'] ?? '')) ?>
                                        </strong>
                                        <span style="color: #94A3B8; font-size: 0.72rem;">
                                            <?= date('d/m/Y H:i', strtotime($conv['date_envoi'])) ?>
                                        </span>
                                    </div>
                                    <p class="mb-0" style="color: #334155; font-size: 0.88rem;">
                                        <?= e($conv['contenu'] ?? '') ?>
                                    </p>
                                </div>
                            <?php endforeach; ?>
                        </div>
                    <?php endif; ?>

                <?php elseif (empty($messages)): ?>

                    <div class="text-center py-5" style="color: #94A3B8;">
                        <i class="fas fa-inbox d-block mb-3" style="font-size: 3rem; color: #CBD5E1;"></i>
                        <p class="mb-0">Aucun message.</p>
                    </div>

                <?php else: ?>

                    <?php foreach ($messages as $item):
                        $nom = $vue === 'envoyes'
                             ? (($item['destinataire_prenom'] ?? '') . ' ' . ($item['destinataire_nom'] ?? ''))
                             : (($item['parent_prenom'] ?? '') . ' ' . ($item['parent_nom'] ?? ''));
                    ?>
                        <div class="py-3 border-bottom" style="border-color: #F1F5F9 !important;">
                            <div class="d-flex justify-content-between gap-3 flex-wrap">
                                <div class="flex-grow-1 min-w-0">
                                    <a class="fw-semibold text-decoration-none d-block mb-1"
                                       href="admin_messagerie.php?vue=message&id=<?= (int)$item['id_message'] ?>"
                                       style="color: #0A2540; font-size: 0.95rem;">
                                        <?= e(trim($nom) ?: 'Correspondant') ?>
                                    </a>
                                    <div style="color: #334155; font-size: 0.9rem;">
                                        <?= e($item['sujet'] ?? '(Sans sujet)') ?>
                                    </div>
                                    <div class="text-truncate mt-1" style="max-width: 540px; color: #94A3B8; font-size: 0.82rem;">
                                        <?= e($item['contenu'] ?? '') ?>
                                    </div>
                                </div>

                                <div class="text-end">
                                    <div style="color: #94A3B8; font-size: 0.78rem;">
                                        <?= e($item['date_envoi'] ?? '') ?>
                                    </div>
                                    <div class="mt-1 d-flex gap-1 justify-content-end flex-wrap">
                                        <?php if ($vue === 'inbox' && !(int)($item['lu'] ?? 0)): ?>
                                            <span class="badge rounded-pill fw-bold"
                                                  style="background: #D4AF37; color: #0A2540; font-size: 0.65rem; padding: 4px 10px;">
                                                Nouveau
                                            </span>
                                        <?php endif; ?>
                                        <?php if ($vue === 'archives'): ?>
                                            <span class="badge rounded-pill fw-semibold"
                                                  style="background: #64748B; color: white; font-size: 0.65rem; padding: 4px 10px;">
                                                <i class="fas fa-archive"></i> Archivé
                                            </span>
                                        <?php endif; ?>
                                        <?php if (!empty($item['fichier_chemin'])): ?>
                                            <span class="badge rounded-pill fw-semibold"
                                                  style="background: #F1F5F9; color: #64748B; font-size: 0.65rem; padding: 4px 8px;">
                                                <i class="fas fa-paperclip"></i>
                                            </span>
                                        <?php endif; ?>
                                    </div>

                                    <div class="mt-2 d-flex gap-1 justify-content-end">
                                        <?php if ($vue === 'archives'): ?>
                                            <form method="post" class="d-inline">
                                                <input type="hidden" name="csrf_token" value="<?= e($_SESSION['csrf_token']) ?>">
                                                <input type="hidden" name="action" value="restaurer">
                                                <input type="hidden" name="id" value="<?= (int)$item['id_message'] ?>">
                                                <button type="submit" class="btn btn-sm rounded-3"
                                                        style="background: #DBEAFE; color: #1E40AF; border: none; padding: 4px 10px;"
                                                        title="Restaurer">
                                                    <i class="fas fa-undo"></i>
                                                </button>
                                            </form>
                                        <?php else: ?>
                                            <form method="post" class="d-inline">
                                                <input type="hidden" name="csrf_token" value="<?= e($_SESSION['csrf_token']) ?>">
                                                <input type="hidden" name="action" value="archiver">
                                                <input type="hidden" name="id" value="<?= (int)$item['id_message'] ?>">
                                                <button type="submit" class="btn btn-sm rounded-3"
                                                        style="background: #FEF3C7; color: #92400E; border: none; padding: 4px 10px;"
                                                        title="Archiver">
                                                    <i class="fas fa-archive"></i>
                                                </button>
                                            </form>
                                        <?php endif; ?>
                                        <form method="post" class="d-inline"
                                              onsubmit="return confirm('Supprimer définitivement ce message ?')">
                                            <input type="hidden" name="csrf_token" value="<?= e($_SESSION['csrf_token']) ?>">
                                            <input type="hidden" name="action" value="supprimer_definitivement">
                                            <input type="hidden" name="id" value="<?= (int)$item['id_message'] ?>">
                                            <button type="submit" class="btn btn-sm rounded-3"
                                                    style="background: #FEE2E2; color: #DC2626; border: none; padding: 4px 10px;"
                                                    title="Supprimer">
                                                <i class="fas fa-trash"></i>
                                            </button>
                                        </form>
                                    </div>
                                </div>
                            </div>
                        </div>
                    <?php endforeach; ?>

                <?php endif; ?>
                </div>
            </section>
        </div>

        <!-- ===== COLONNE FORMULAIRE ===== -->
        <div class="col-lg-4">
            <section class="card border-0 rounded-4 shadow-sm overflow-hidden" style="position: sticky; top: 1rem;">
                <div class="card-header text-white py-3 px-4 border-0"
                     style="background: linear-gradient(135deg, #0A2540 0%, #1E3A5F 100%);">
                    <strong class="fw-bold">
                        <i class="fas fa-pen me-2" style="color: #D4AF37;"></i>
                        <?= $repondre_message ? 'Répondre' : 'Nouveau message' ?>
                    </strong>
                </div>
                <div class="card-body p-4">
                    <form method="post" enctype="multipart/form-data">
                        <input type="hidden" name="csrf_token" value="<?= e($_SESSION['csrf_token']) ?>">
                        <input type="hidden" name="action" value="<?= $repondre_message ? 'repondre' : 'envoyer' ?>">
                        <?php if ($repondre_message): ?>
                            <input type="hidden" name="repondre_id" value="<?= (int)$repondre_message['id_message'] ?>">
                        <?php endif; ?>

                        <?php if (!$repondre_message): ?>
                            <label class="form-label fw-semibold small text-uppercase"
                                   style="color: #0A2540; letter-spacing: 0.04em; font-size: 0.75rem;">
                                Destinataire
                            </label>
                            <select name="destinataire_id[]" class="form-select mb-3 rounded-3 fw-medium" required
                                    style="border: 2px solid #E2E8F0; padding: 10px 14px; font-size: 0.9rem;">
                                <option value="">Sélectionner</option>
                                <?php foreach ($destinataires_groupes as $groupe => $destinataires): ?>
                                    <optgroup label="<?= e($groupe) ?>">
                                        <?php foreach ($destinataires as $dest): ?>
                                            <option value="<?= e($dest['type'] . ':' . $dest['id_utilisateur']) ?>">
                                                <?= e($dest['prenom'] . ' ' . $dest['nom']) ?>
                                            </option>
                                        <?php endforeach; ?>
                                    </optgroup>
                                <?php endforeach; ?>
                            </select>

                            <label class="form-label fw-semibold small text-uppercase"
                                   style="color: #0A2540; letter-spacing: 0.04em; font-size: 0.75rem;">
                                Sujet
                            </label>
                            <input type="text" name="sujet" class="form-control mb-3 rounded-3" maxlength="255" required
                                   placeholder="Objet du message"
                                   style="border: 2px solid #E2E8F0; padding: 10px 14px; font-size: 0.9rem;">
                        <?php else: ?>
                            <div class="alert border-0 rounded-3 mb-3 d-flex align-items-center"
                                 style="background: #F8FAFC; color: #334155; border-left: 3px solid #D4AF37 !important; font-size: 0.88rem;">
                                <i class="fas fa-reply me-2" style="color: #D4AF37;"></i>
                                Réponse à <strong class="ms-1" style="color: #0A2540;">
                                    <?= e(($repondre_message['prenom'] ?? '') . ' ' . ($repondre_message['nom'] ?? '')) ?>
                                </strong>
                            </div>
                        <?php endif; ?>

                        <label class="form-label fw-semibold small text-uppercase"
                               style="color: #0A2540; letter-spacing: 0.04em; font-size: 0.75rem;">
                            Message
                        </label>
                        <textarea name="contenu" class="form-control mb-3 rounded-3" rows="7" required
                                  placeholder="Écrivez votre message..."
                                  style="border: 2px solid #E2E8F0; padding: 10px 14px; font-size: 0.9rem;"></textarea>

                        <label class="form-label fw-semibold small text-uppercase"
                               style="color: #0A2540; letter-spacing: 0.04em; font-size: 0.75rem;">
                            Pièce jointe
                        </label>
                        <input type="file" name="fichier" class="form-control mb-3 rounded-3"
                               style="border: 2px solid #E2E8F0; padding: 8px 14px; font-size: 0.85rem;">
                        <small class="d-block text-secondary mb-3" style="font-size: 0.75rem;">
                            Formats acceptés : PDF, DOC, XLS, PPT, JPG, PNG, ZIP, RAR, TXT — max 10 Mo
                        </small>

                        <button class="btn w-100 rounded-3 fw-bold text-white"
                                type="submit"
                                style="background: #0A2540; border: none; padding: 12px; font-size: 0.9rem; letter-spacing: 0.02em;">
                            <i class="fas fa-paper-plane me-2" style="color: #D4AF37;"></i>Envoyer
                        </button>
                    </form>
                </div>
            </section>
        </div>

    </div>
</main>

<!-- ===== BOOTSTRAP JS ===== -->
<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/js/bootstrap.bundle.min.js"></script>

</body>
</html>