<?php
// admin_salaire.php - Gestion des salaires avec paramètres de paie
session_start();

if (!isset($_SESSION['user_id'])) {
    header('Location: login.php');
    exit;
}

require_once 'database.php';
require_once 'calcul_paie.php';

$message = '';
$message_type = '';

// ===== DÉTERMINER LE TYPE D'UTILISATEUR =====
$type_utilisateur = $_SESSION['type_utilisateur'] ?? '';
$role_nom         = $_SESSION['role_nom'] ?? '';
$user_id          = (int)$_SESSION['user_id'];

$acces_autorise  = false;
$est_directeur   = false;
$est_responsable = false;
$type_etablissement_responsable = null;
$type_etablissement_responsable_id = null;

$roles_autorises = ['PROMOTEUR', 'DG', 'DGA', 'DAF'];

if ($type_utilisateur === 'utilisateur') {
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
        if (in_array($role_nom, ['PROMOTEUR', 'DG', 'DGA', 'DAF','COMPTABLE'])) {
            $est_directeur = true;
        }
    }
} elseif ($type_utilisateur === 'personnel') {
    $stmt = $pdo->prepare("
        SELECT p.*, r.nom_role
        FROM personnel_administratif p
        LEFT JOIN roles r ON p.id_role = r.id_role
        WHERE p.id_personnel = ? AND p.actif = 1
    ");
    $stmt->execute([$user_id]);
    $personnel = $stmt->fetch();

    if ($personnel && in_array($personnel['nom_role'], $roles_autorises)) {
        $acces_autorise = true;
        $role_nom = $personnel['nom_role'];
        $_SESSION['nom']      = $personnel['nom'];
        $_SESSION['prenom']   = $personnel['prenom'];
        $_SESSION['role_nom'] = $personnel['nom_role'];

        if ($role_nom === 'RESPONSABLE_PEDAGOGIQUE') {
            $est_responsable = true;
            $type_etablissement_responsable = $personnel['cycle'] ?? '';

            if (!empty($type_etablissement_responsable)) {
                $stmt2 = $pdo->prepare("SELECT id_niveau FROM niveaux WHERE LOWER(libelle) LIKE ?");
                $stmt2->execute(['%' . strtolower($type_etablissement_responsable) . '%']);
                $type = $stmt2->fetch();
                if ($type) {
                    $type_etablissement_responsable_id = $type['id_niveau'];
                }
            }
        } else {
            $est_directeur = true;
        }
    }
}

if (!$acces_autorise) {
    header('Location: acces_refuse.php');
    exit;
}

// =============================================
// ✅ Récupération du BON utilisateur selon son type
// =============================================
$user = null;

if ($type_utilisateur === 'personnel') {
    $stmt = $pdo->prepare("SELECT * FROM personnel_administratif WHERE id_personnel = ?");
    $stmt->execute([$user_id]);
    $user = $stmt->fetch();
} elseif ($type_utilisateur === 'utilisateur') {
    $stmt = $pdo->prepare("
        SELECT u.*, r.nom_role 
        FROM utilisateurs u
        LEFT JOIN roles r ON u.id_role = r.id_role
        WHERE u.id_utilisateur = ?
    ");
    $stmt->execute([$user_id]);
    $user = $stmt->fetch();
    if ($user && !empty($user['nom_role'])) {
        $role_nom = $user['nom_role'];
    }
}

// Fallback : utilise la session si la BDD ne renvoie rien
if (!$user) {
    $user = [
        'nom'    => $_SESSION['nom']    ?? '',
        'prenom' => $_SESSION['prenom'] ?? ''
    ];
}

// =============================================
// ✅ FONCTION : LIEN TABLEAU DE BORD SELON LE RÔLE
// =============================================
function lienTableauDeBord(string $role_nom): string {
    switch ($role_nom) {
        case 'PROMOTEUR':               return 'admin.php';
        case 'DG':                      return 'admin_dg.php';
        case 'DGA':                     return 'admin_dg.php';
        case 'DAF':                     return 'admin_daf.php';
        case 'COMPTABLE':               return 'admin_comptable.php';
        default:                        return 'admin_daf.php';
    }
}
$lien_dashboard = lienTableauDeBord($role_nom);

// =============================================
// AJOUT DES COLONNES SI ELLES N'EXISTENT PAS
// =============================================
try {
    $colonnes_a_verifier = [
        "type_enseignant ENUM('fixe', 'vacataire', 'prestataire') DEFAULT 'fixe'",
        "heures_travaillees DECIMAL(8,2) DEFAULT 0",
        "taux_horaire DECIMAL(12,2) DEFAULT 0",
        "created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP",
        "updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP",
        "mois_paiement VARCHAR(7) DEFAULT NULL",
        "nom_employe VARCHAR(255) DEFAULT NULL",
        "prenom_employe VARCHAR(255) DEFAULT NULL",
        "minutes_retard DECIMAL(10,2) DEFAULT 0",
        "heures_annulees DECIMAL(8,2) DEFAULT 0"
    ];

    foreach ($colonnes_a_verifier as $colonne_def) {
        $nom_colonne = explode(' ', $colonne_def)[0];
        $stmt = $pdo->query("SHOW COLUMNS FROM salaires LIKE '$nom_colonne'");
        if ($stmt->rowCount() == 0) {
            $pdo->exec("ALTER TABLE salaires ADD COLUMN $colonne_def");
        }
    }

    try {
        $pdo->exec("ALTER TABLE salaires DROP INDEX uq_utilisateur_mois_annee");
    } catch (PDOException $e) {}
} catch (PDOException $e) {}

// =============================================
// TRAITEMENT DES FORMULAIRES
// =============================================
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action'])) {
    $action = $_POST['action'];

    if ($action === 'add' || $action === 'edit') {
        $id              = (int)($_POST['id_salaire'] ?? 0);
        $id_utilisateur  = (int)($_POST['id_utilisateur'] ?? 0);
        $type_employe    = $_POST['type_employe'] ?? 'personnel';
        $type_enseignant = $_POST['type_enseignant'] ?? 'fixe';
        $mois            = (int)($_POST['mois'] ?? date('m'));
        $annee           = (int)($_POST['annee'] ?? date('Y'));
        $mois_paiement   = str_pad($mois, 2, '0', STR_PAD_LEFT) . '-' . $annee;

        $nom_employe    = trim($_POST['nom_employe'] ?? '');
        $prenom_employe = trim($_POST['prenom_employe'] ?? '');

        if ($id_utilisateur > 0 && empty($nom_employe)) {
            $nom_employe    = '';
            $prenom_employe = '';

            $stmt = $pdo->prepare("SELECT nom, prenom FROM enseignants WHERE id_enseignant = ? AND actif = 1 LIMIT 1");
            $stmt->execute([$id_utilisateur]);
            $employe = $stmt->fetch();
            if ($employe) {
                $nom_employe    = $employe['nom'];
                $prenom_employe = $employe['prenom'];
            } else {
                $stmt = $pdo->prepare("SELECT nom, prenom FROM personnel_administratif WHERE id_personnel = ? AND actif = 1 LIMIT 1");
                $stmt->execute([$id_utilisateur]);
                $employe = $stmt->fetch();
                if ($employe) {
                    $nom_employe    = $employe['nom'];
                    $prenom_employe = $employe['prenom'];
                }
            }
        }

        $auto_presence        = isset($_POST['auto_presence']) && $_POST['auto_presence'] == '1';
        $minutes_retard       = 0;
        $heures_annulees_calc = 0;
        $detail_message       = '';

        if ($auto_presence && $id_utilisateur > 0) {
            $resultat_paie = calculerPaieEmploye($id_utilisateur, $type_employe, $mois, $annee, $pdo);

            if ($resultat_paie) {
                if ($resultat_paie['type_contrat'] === 'PRESTATAIRE') {
                    $type_enseignant = 'prestataire';
                    $_POST['heures_travaillees'] = $resultat_paie['heures_validees'];
                    $_POST['taux_horaire']       = $resultat_paie['taux_horaire_moyen'];
                    $_POST['montant']            = number_format($resultat_paie['salaire_brut'], 2, '.', '');
                    $heures_annulees_calc        = $resultat_paie['heures_annulees'];
                    $retenue_heures_manquees     = $resultat_paie['heures_annulees'] * max(0, $resultat_paie['taux_horaire_moyen'] ?? 0);
                    $retenues_manuelles          = (float)str_replace(',', '.', $_POST['retenues'] ?? 0);
                    $_POST['retenues']           = number_format($retenues_manuelles + $retenue_heures_manquees, 2, '.', '');
                    $detail_message = sprintf(
                        ' (%.1fh validées, %.1fh annulées, retenue de %.0f FCFA)',
                        $resultat_paie['heures_validees'],
                        $resultat_paie['heures_annulees'],
                        $retenue_heures_manquees
                    );
                } else {
                    $type_enseignant = ($type_employe === 'enseignant') ? 'fixe' : $type_enseignant;
                    $_POST['montant'] = number_format($resultat_paie['salaire_base'], 2, '.', '');
                    $minutes_retard   = $resultat_paie['minutes_retard'];
                    $retenues_manuelles = (float)str_replace(',', '.', $_POST['retenues'] ?? 0);
                    $_POST['retenues']  = number_format($retenues_manuelles + $resultat_paie['penalites'], 2, '.', '');
                    if ($resultat_paie['penalites'] > 0) {
                        $detail_message = sprintf(
                            ' (%.0f min de retard sur le mois, pénalité de %.0f FCFA appliquée)',
                            $resultat_paie['minutes_retard'],
                            $resultat_paie['penalites']
                        );
                    }
                }
            } else {
                $detail_message = ' ⚠️ Aucune donnée de présence exploitable trouvée pour le calcul automatique.';
            }
        }

        $heures_travaillees = (float)str_replace(',', '.', $_POST['heures_travaillees'] ?? 0);
        $taux_horaire       = (float)str_replace(',', '.', $_POST['taux_horaire'] ?? 0);

        if ($type_enseignant === 'vacataire' || $type_enseignant === 'prestataire') {
            $montant = $heures_travaillees * $taux_horaire;
        } else {
            $montant = (float)str_replace(',', '.', $_POST['montant'] ?? 0);
        }

        $primes        = (float)str_replace(',', '.', $_POST['primes'] ?? 0);
        $retenues      = (float)str_replace(',', '.', $_POST['retenues'] ?? 0);
        $montant_paye  = (float)str_replace(',', '.', $_POST['montant_paye'] ?? 0);
        $date_paiement = !empty($_POST['date_paiement']) ? $_POST['date_paiement'] : date('Y-m-d H:i:s');
        $paye_par      = (int)($_SESSION['user_id'] ?? 1);

        $salaire_net = $montant + $primes - $retenues;
        $reste       = $salaire_net - $montant_paye;

        if ($reste <= 0 && $montant_paye > 0) {
            $reste  = 0;
            $statut = 'PAYE';
        } elseif ($montant_paye > 0 && $reste > 0) {
            $statut = 'PARTIEL';
        } else {
            $statut = 'EN_ATTENTE';
        }

        if (!empty($nom_employe) && !empty($prenom_employe) && $mois > 0 && $annee > 0) {
            try {
                $pdo->beginTransaction();

                if ($action === 'edit' && $id > 0) {
                    $stmt = $pdo->prepare("UPDATE salaires SET 
                        id_utilisateur = :id_utilisateur,
                        type_employe = :type_employe,
                        type_enseignant = :type_enseignant,
                        mois = :mois,
                        annee = :annee,
                        mois_paiement = :mois_paiement,
                        nom_employe = :nom_employe,
                        prenom_employe = :prenom_employe,
                        heures_travaillees = :heures_travaillees,
                        taux_horaire = :taux_horaire,
                        montant = :montant,
                        primes = :primes,
                        retenues = :retenues,
                        minutes_retard = :minutes_retard,
                        heures_annulees = :heures_annulees,
                        salaire_net = :salaire_net,
                        montant_paye = :montant_paye,
                        reste = :reste,
                        date_paiement = :date_paiement,
                        statut = :statut,
                        paye_par = :paye_par,
                        updated_at = CURRENT_TIMESTAMP
                        WHERE id_salaire = :id");

                    $stmt->execute([
                        ':id_utilisateur'    => $id_utilisateur,
                        ':type_employe'      => $type_employe,
                        ':type_enseignant'   => $type_enseignant,
                        ':mois'              => $mois,
                        ':annee'             => $annee,
                        ':mois_paiement'     => $mois_paiement,
                        ':nom_employe'       => $nom_employe,
                        ':prenom_employe'    => $prenom_employe,
                        ':heures_travaillees'=> $heures_travaillees,
                        ':taux_horaire'      => $taux_horaire,
                        ':montant'           => $montant,
                        ':primes'            => $primes,
                        ':retenues'          => $retenues,
                        ':minutes_retard'    => $minutes_retard,
                        ':heures_annulees'   => $heures_annulees_calc,
                        ':salaire_net'       => $salaire_net,
                        ':montant_paye'      => $montant_paye,
                        ':reste'             => $reste,
                        ':date_paiement'     => $date_paiement,
                        ':statut'            => $statut,
                        ':paye_par'          => $paye_par,
                        ':id'                => $id
                    ]);
                    $target_id = $id;
                    $message = '✅ Salaire mis à jour avec succès !' . $detail_message;
                    $message_type = 'success';
                } else {
                    $stmt = $pdo->prepare("SELECT id_salaire FROM salaires 
                        WHERE nom_employe = :nom_employe 
                        AND prenom_employe = :prenom_employe 
                        AND mois = :mois 
                        AND annee = :annee");
                    $stmt->execute([
                        ':nom_employe'    => $nom_employe,
                        ':prenom_employe' => $prenom_employe,
                        ':mois'           => $mois,
                        ':annee'          => $annee
                    ]);

                    if ($stmt->fetch()) {
                        throw new Exception("Un salaire existe déjà pour cet employé pour ce mois !");
                    }

                    $stmt = $pdo->prepare("INSERT INTO salaires 
                        (id_utilisateur, type_employe, type_enseignant, mois, annee, mois_paiement,
                        nom_employe, prenom_employe,
                        heures_travaillees, taux_horaire, montant, primes, retenues, 
                        minutes_retard, heures_annulees,
                        salaire_net, montant_paye, reste, date_paiement, statut, paye_par, 
                        created_at) 
                        VALUES (:id_utilisateur, :type_employe, :type_enseignant, :mois, :annee, :mois_paiement,
                        :nom_employe, :prenom_employe,
                        :heures_travaillees, :taux_horaire, :montant, :primes, :retenues, 
                        :minutes_retard, :heures_annulees,
                        :salaire_net, :montant_paye, :reste, :date_paiement, :statut, :paye_par, 
                        NOW())");

                    $stmt->execute([
                        ':id_utilisateur'    => $id_utilisateur,
                        ':type_employe'      => $type_employe,
                        ':type_enseignant'   => $type_enseignant,
                        ':mois'              => $mois,
                        ':annee'             => $annee,
                        ':mois_paiement'     => $mois_paiement,
                        ':nom_employe'       => $nom_employe,
                        ':prenom_employe'    => $prenom_employe,
                        ':heures_travaillees'=> $heures_travaillees,
                        ':taux_horaire'      => $taux_horaire,
                        ':montant'           => $montant,
                        ':primes'            => $primes,
                        ':retenues'          => $retenues,
                        ':minutes_retard'    => $minutes_retard,
                        ':heures_annulees'   => $heures_annulees_calc,
                        ':salaire_net'       => $salaire_net,
                        ':montant_paye'      => $montant_paye,
                        ':reste'             => $reste,
                        ':date_paiement'     => $date_paiement,
                        ':statut'            => $statut,
                        ':paye_par'          => $paye_par
                    ]);

                    $target_id = $pdo->lastInsertId();
                    $message = '✅ Salaire ajouté avec succès !' . $detail_message;
                    $message_type = 'success';
                }

                $pdo->commit();

            } catch (Exception $e) {
                $pdo->rollBack();
                $message = '❌ Erreur : ' . $e->getMessage();
                $message_type = 'error';
            }
        } else {
            $message = '⚠️ Veuillez saisir le nom et le prénom de l\'employé ou sélectionner un utilisateur.';
            $message_type = 'error';
        }
    }

    if ($action === 'pay') {
        $id_salaire       = (int)($_POST['id_salaire'] ?? 0);
        $montant_paiement = (float)str_replace(',', '.', $_POST['montant_paiement'] ?? 0);
        $date_paiement    = !empty($_POST['date_paiement']) ? $_POST['date_paiement'] : date('Y-m-d H:i:s');

        if ($id_salaire > 0 && $montant_paiement > 0) {
            try {
                $pdo->beginTransaction();

                $stmt = $pdo->prepare("SELECT * FROM salaires WHERE id_salaire = ? FOR UPDATE");
                $stmt->execute([$id_salaire]);
                $sal = $stmt->fetch();

                if ($sal) {
                    $nouveau_montant_paye = (float)$sal['montant_paye'] + $montant_paiement;
                    $salaire_net          = (float)$sal['salaire_net'];
                    $nouveau_reste        = $salaire_net - $nouveau_montant_paye;

                    if ($nouveau_reste <= 0) {
                        $nouveau_reste = 0;
                        $statut = 'PAYE';
                    } else {
                        $statut = 'PARTIEL';
                    }

                    $stmt = $pdo->prepare("UPDATE salaires SET 
                        montant_paye = ?, 
                        reste = ?, 
                        statut = ?, 
                        date_paiement = ?, 
                        paye_par = ?,
                        updated_at = CURRENT_TIMESTAMP 
                        WHERE id_salaire = ?");
                    $stmt->execute([
                        $nouveau_montant_paye,
                        $nouveau_reste,
                        $statut,
                        $date_paiement,
                        $_SESSION['user_id'] ?? 1,
                        $id_salaire
                    ]);

                    $pdo->commit();
                    $message = '✅ Paiement enregistré avec succès !';
                    $message_type = 'success';
                } else {
                    throw new Exception("Enregistrement de salaire introuvable.");
                }
            } catch (Exception $e) {
                $pdo->rollBack();
                $message = '❌ Erreur lors du paiement : ' . $e->getMessage();
                $message_type = 'error';
            }
        } else {
            $message = '⚠️ Veuillez entrer un montant de paiement valide.';
            $message_type = 'error';
        }
    }
}

if (isset($_GET['delete']) && is_numeric($_GET['delete'])) {
    $id = (int)$_GET['delete'];
    try {
        $pdo->prepare("DELETE FROM salaires WHERE id_salaire = ?")->execute([$id]);
        $message = '🗑️ Salaire supprimé avec succès !';
        $message_type = 'success';
    } catch (PDOException $e) {
        $message = '❌ Erreur lors de la suppression.';
        $message_type = 'error';
    }
}

// Récupération des enseignants
$enseignants = [];
try {
    $stmt = $pdo->query("
        SELECT 
            e.id_enseignant AS id_employe,
            e.nom, e.prenom, 'enseignant' AS type_employe,
            e.statut_emploi, e.id_enseignant AS id_utilisateur, e.id_niveau,
            COALESCE(pp.salaire_fixe, 0) AS salaire_base,
            COALESCE(pp.taux_horaire, 0) AS taux_horaire,
            COALESCE(pp.penalite_retard_minute, 0) AS penalite_retard,
            n.libelle AS niveau_libelle,
            CASE 
                WHEN UPPER(e.statut_emploi) = 'PRESTATAIRE' OR UPPER(e.statut_emploi) = 'VACATAIRE' THEN 'prestataire'
                ELSE 'fixe'
            END AS type_enseignant
        FROM enseignants e
        LEFT JOIN parametres_paie pp ON e.id_niveau = pp.id_niveau AND pp.type_employe = 'enseignant'
        LEFT JOIN niveaux n ON e.id_niveau = n.id_niveau
        WHERE e.actif = 1
        ORDER BY e.nom ASC, e.prenom ASC
    ");
    $enseignants = $stmt->fetchAll();
} catch (PDOException $e) {
    $enseignants = [];
    error_log("Erreur récupération enseignants: " . $e->getMessage());
}

// Récupération du personnel
$personnel = [];
try {
    $stmt = $pdo->query("
        SELECT 
            p.id_personnel AS id_employe, p.nom, p.prenom,
            'personnel' AS type_employe, NULL AS statut_emploi,
            p.id_personnel AS id_utilisateur, NULL AS id_niveau,
            COALESCE(pp.salaire_fixe, 0) AS salaire_base,
            COALESCE(pp.taux_horaire, 0) AS taux_horaire,
            COALESCE(pp.penalite_retard_minute, 0) AS penalite_retard,
            'Personnel' AS niveau_libelle, NULL AS type_enseignant
        FROM personnel_administratif p
        LEFT JOIN parametres_paie pp ON pp.type_employe = 'personnel' AND (pp.id_niveau = 0 OR pp.id_niveau IS NULL)
        WHERE p.actif = 1
        ORDER BY p.nom ASC, p.prenom ASC
    ");
    $personnel = $stmt->fetchAll();
} catch (PDOException $e) {
    $personnel = [];
    error_log("Erreur récupération personnel: " . $e->getMessage());
}

$utilisateurs = array_merge($enseignants, $personnel);
usort($utilisateurs, function ($a, $b) {
    return strcmp($a['nom'] ?? '', $b['nom'] ?? '');
});

$search            = trim($_GET['search'] ?? '');
$f_mois            = isset($_GET['mois']) && $_GET['mois'] !== '' ? (int)$_GET['mois'] : 0;
$f_annee           = isset($_GET['annee']) && $_GET['annee'] !== '' ? (int)$_GET['annee'] : 0;
$f_statut          = $_GET['statut'] ?? '';
$f_type            = $_GET['type_employe'] ?? '';
$f_type_enseignant = $_GET['type_enseignant'] ?? '';

$query  = "SELECT s.* FROM salaires s WHERE 1=1";
$params = [];

if (!empty($search)) {
    $query .= " AND (s.nom_employe LIKE :search OR s.prenom_employe LIKE :search)";
    $params[':search'] = "%$search%";
}
if ($f_mois > 0)                { $query .= " AND s.mois = :mois";                       $params[':mois'] = $f_mois; }
if ($f_annee > 0)               { $query .= " AND s.annee = :annee";                     $params[':annee'] = $f_annee; }
if (!empty($f_statut))          { $query .= " AND s.statut = :statut";                   $params[':statut'] = $f_statut; }
if (!empty($f_type))            { $query .= " AND s.type_employe = :type_employe";       $params[':type_employe'] = $f_type; }
if (!empty($f_type_enseignant)) { $query .= " AND s.type_enseignant = :type_enseignant"; $params[':type_enseignant'] = $f_type_enseignant; }

$query .= " ORDER BY s.annee DESC, s.mois DESC, s.nom_employe ASC";

$stmt = $pdo->prepare($query);
$stmt->execute($params);
$salaires = $stmt->fetchAll();

$total_salaires        = count($salaires);
$total_masse_salariale = array_sum(array_column($salaires, 'salaire_net'));
$total_paye            = array_sum(array_column($salaires, 'montant_paye'));
$total_reste           = array_sum(array_column($salaires, 'reste'));
$total_heures          = array_sum(array_column($salaires, 'heures_travaillees'));

$stats = [
    'total'     => $total_salaires,
    'payes'     => count(array_filter($salaires, fn($s) => $s['statut'] === 'PAYE')),
    'partiels'  => count(array_filter($salaires, fn($s) => $s['statut'] === 'PARTIEL')),
    'non_payes' => count(array_filter($salaires, fn($s) => $s['statut'] === 'EN_ATTENTE')),
];

$mois_liste = [
    1 => 'Janvier', 2 => 'Février', 3 => 'Mars', 4 => 'Avril',
    5 => 'Mai', 6 => 'Juin', 7 => 'Juillet', 8 => 'Août',
    9 => 'Septembre', 10 => 'Octobre', 11 => 'Novembre', 12 => 'Décembre'
];

$annees_disponibles = range(date('Y') - 2, date('Y') + 1);

$edit_salaire = null;
$open_modal_on_load = false;
if (isset($_GET['action']) && $_GET['action'] === 'edit' && isset($_GET['id'])) {
    $stmt = $pdo->prepare("SELECT * FROM salaires WHERE id_salaire = ?");
    $stmt->execute([(int)$_GET['id']]);
    $edit_salaire = $stmt->fetch();
    if ($edit_salaire) $open_modal_on_load = true;
}

// =============================================
// ✅ FONCTIONS UTILITAIRES
// =============================================
function formatMontant(mixed $montant): string {
    return number_format((float)($montant ?? 0), 0, ',', ' ') . ' FCFA';
}

function getTypeEnseignantLabel(?string $type): string {
    $normalized = $type === 'vacataire' ? 'prestataire' : (string)($type ?? 'fixe');
    $labels = [
        'fixe'        => '📌 Permanent (salaire mensuel)',
        'prestataire' => '📄 Prestataire (à l\'heure)',
        'vacataire'   => '📄 Prestataire (à l\'heure)'
    ];
    return $labels[$normalized] ?? (string)$type;
}

function formatDate(?string $date): string {
    if (empty($date)) return '-';
    return date('d/m/Y H:i', strtotime($date));
}

function getEmployeNom(?array $salaire): string {
    if (is_array($salaire)
        && !empty($salaire['nom_employe'])
        && !empty($salaire['prenom_employe'])) {
        return trim($salaire['prenom_employe'] . ' ' . $salaire['nom_employe']);
    }
    return 'Employé non défini';
}

// Variables sidebar basées sur la SESSION en priorité
$sidebar_prenom    = $_SESSION['prenom'] ?? ($user['prenom'] ?? '');
$sidebar_nom       = $_SESSION['nom']    ?? ($user['nom']    ?? '');
$sidebar_initiales = strtoupper(substr($sidebar_prenom, 0, 1) . substr($sidebar_nom, 0, 1));
$sidebar_fullname  = trim($sidebar_prenom . ' ' . $sidebar_nom);

// Libellé lisible du rôle
$role_libelle = ucwords(strtolower(str_replace('_', ' ', $role_nom)));
?>
<!DOCTYPE html>
<html lang="fr">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Gestion des Salaires - CSHA</title>

    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet">
    <link href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.5.1/css/all.min.css" rel="stylesheet">
    <link href="https://fonts.googleapis.com/css2?family=Playfair+Display:wght@700;900&family=Inter:wght@300;400;500;600;700;800&display=swap" rel="stylesheet">

    <style>
        .fw-black { font-weight: 900 !important; }
        .min-w-0  { min-width: 0 !important; }
        @media (min-width: 992px) { main { margin-left: 260px !important; } }
        body { font-family: 'Inter', sans-serif; background: #F1F5F9; color: #1e293b; }

        .badge-statut-sal {
            display: inline-block; padding: 5px 14px; border-radius: 50rem;
            font-size: 0.72rem; font-weight: 700;
        }
        .badge-statut-sal.PAYE       { background: #DCFCE7; color: #166534; }
        .badge-statut-sal.PARTIEL    { background: #FEF3C7; color: #92400E; }
        .badge-statut-sal.EN_ATTENTE { background: #FEE2E2; color: #991B1B; }

        .badge-type-emp {
            display: inline-block; padding: 4px 12px; border-radius: 50rem;
            font-size: 0.7rem; font-weight: 700;
            background: #DBEAFE; color: #1E40AF;
        }

        .badge-categorie {
            display: inline-block; padding: 4px 12px; border-radius: 50rem;
            font-size: 0.68rem; font-weight: 700;
        }
        .badge-categorie.fixe        { background: #DCFCE7; color: #166534; }
        .badge-categorie.prestataire { background: #DBEAFE; color: #1E40AF; }
        .badge-categorie.vacataire   { background: #FEF3C7; color: #92400E; }
    </style>
</head>
<body>

<div class="d-flex" style="min-height: 100vh;">

    <!-- SIDEBAR MOBILE -->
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
                <!-- ✅ LIEN TABLEAU DE BORD DYNAMIQUE -->
                <a href="<?= htmlspecialchars($lien_dashboard) ?>" class="d-flex align-items-center gap-2 px-3 py-2 rounded-3 mb-1 text-decoration-none fw-medium" style="color: rgba(255,255,255,0.65); font-size: 0.875rem;"><i class="fas fa-tachometer-alt" style="width: 20px; text-align: center;"></i> Tableau de bord</a>
                <a href="admin_inscriptions.php" class="d-flex align-items-center gap-2 px-3 py-2 rounded-3 mb-1 text-decoration-none fw-medium" style="color: rgba(255,255,255,0.65); font-size: 0.875rem;"><i class="fas fa-clipboard-list" style="width: 20px; text-align: center;"></i> Inscriptions</a>
                <a href="admin_paiements.php" class="d-flex align-items-center gap-2 px-3 py-2 rounded-3 mb-1 text-decoration-none fw-medium" style="color: rgba(255,255,255,0.65); font-size: 0.875rem;"><i class="fas fa-money-bill-wave" style="width: 20px; text-align: center;"></i> Paiements</a>
                <a href="admin_liste_eleves.php" class="d-flex align-items-center gap-2 px-3 py-2 rounded-3 mb-1 text-decoration-none fw-medium" style="color: rgba(255,255,255,0.65); font-size: 0.875rem;"><i class="fas fa-list" style="width: 20px; text-align: center;"></i> Liste des élèves</a>
                <a href="admin_frais.php" class="d-flex align-items-center gap-2 px-3 py-2 rounded-3 mb-1 text-decoration-none fw-medium" style="color: rgba(255,255,255,0.65); font-size: 0.875rem;"><i class="fas fa-file-invoice-dollar" style="width: 20px; text-align: center;"></i> Frais scolaires</a>
                <a href="admin_salaire.php" class="d-flex align-items-center gap-2 px-3 py-2 rounded-3 mb-1 text-decoration-none fw-medium" style="background: rgba(212, 175, 55, 0.15); color: #D4AF37; border-left: 3px solid #D4AF37; font-size: 0.875rem;"><i class="fas fa-coins" style="width: 20px; text-align: center;"></i> Salaires</a>
                <a href="admin_generer_paie.php" class="d-flex align-items-center gap-2 px-3 py-2 rounded-3 mb-1 text-decoration-none fw-medium" style="color: rgba(255,255,255,0.65); font-size: 0.875rem;"><i class="fas fa-file-invoice" style="width: 20px; text-align: center;"></i> Fiches de paie</a>
                <a href="admin_parametres_paie.php" class="d-flex align-items-center gap-2 px-3 py-2 rounded-3 mb-1 text-decoration-none fw-medium" style="color: rgba(255,255,255,0.65); font-size: 0.875rem;"><i class="fas fa-cog" style="width: 20px; text-align: center;"></i> Paramètres</a>
                <a href="admin_horaires_travail.php" class="d-flex align-items-center gap-2 px-3 py-2 rounded-3 mb-1 text-decoration-none fw-medium" style="color: rgba(255,255,255,0.65); font-size: 0.875rem;"><i class="fas fa-clock" style="width: 20px; text-align: center;"></i> Horaires</a>
                <a href="recus.php" class="d-flex align-items-center gap-2 px-3 py-2 rounded-3 mb-1 text-decoration-none fw-medium" style="color: rgba(255,255,255,0.65); font-size: 0.875rem;"><i class="fas fa-receipt" style="width: 20px; text-align: center;"></i> Reçus</a>

                <a href="logout.php" class="d-flex align-items-center gap-2 px-3 py-2 rounded-3 mt-4 text-decoration-none fw-medium" style="color: #FCA5A5; font-size: 0.875rem;"><i class="fas fa-sign-out-alt" style="width: 20px; text-align: center;"></i> Déconnexion</a>
            </div>
        </div>
    </div>

    <!-- SIDEBAR DESKTOP -->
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
                    <?= htmlspecialchars($sidebar_initiales ?: 'U') ?>
                </div>
                <div class="flex-grow-1 min-w-0">
                    <p class="mb-0 fw-semibold text-white text-truncate" style="font-size: 0.85rem;">
                        <?= htmlspecialchars($sidebar_fullname ?: 'Utilisateur') ?>
                    </p>
                    <span class="badge rounded-pill fw-bold text-uppercase"
                          style="background: rgba(212, 175, 55, 0.2); color: #E8C860; font-size: 0.55rem;">
                        <?= htmlspecialchars($role_libelle ?: 'Administrateur') ?>
                    </span>
                </div>
            </div>
        </div>

        <nav class="flex-grow-1 p-3 overflow-auto">
            <p class="text-uppercase fw-bold mb-2 px-2 mt-2" style="color: rgba(212, 175, 55, 0.7); font-size: 0.65rem; letter-spacing: 0.15em;">Principal</p>
            <!-- ✅ LIEN TABLEAU DE BORD DYNAMIQUE -->
            <a href="<?= htmlspecialchars($lien_dashboard) ?>" class="d-flex align-items-center gap-2 px-3 py-2 rounded-3 mb-1 text-decoration-none fw-medium" style="color: rgba(255,255,255,0.65); font-size: 0.875rem;"><i class="fas fa-tachometer-alt" style="width: 20px; text-align: center;"></i> Tableau de bord</a>
            <a href="admin_inscriptions.php" class="d-flex align-items-center gap-2 px-3 py-2 rounded-3 mb-1 text-decoration-none fw-medium" style="color: rgba(255,255,255,0.65); font-size: 0.875rem;"><i class="fas fa-clipboard-list" style="width: 20px; text-align: center;"></i> Inscriptions</a>
            <a href="admin_paiements.php" class="d-flex align-items-center gap-2 px-3 py-2 rounded-3 mb-1 text-decoration-none fw-medium" style="color: rgba(255,255,255,0.65); font-size: 0.875rem;"><i class="fas fa-money-bill-wave" style="width: 20px; text-align: center;"></i> Paiements</a>
            <a href="admin_liste_eleves.php" class="d-flex align-items-center gap-2 px-3 py-2 rounded-3 mb-1 text-decoration-none fw-medium" style="color: rgba(255,255,255,0.65); font-size: 0.875rem;"><i class="fas fa-list" style="width: 20px; text-align: center;"></i> Liste des élèves</a>
            <a href="admin_frais.php" class="d-flex align-items-center gap-2 px-3 py-2 rounded-3 mb-1 text-decoration-none fw-medium" style="color: rgba(255,255,255,0.65); font-size: 0.875rem;"><i class="fas fa-file-invoice-dollar" style="width: 20px; text-align: center;"></i> Frais scolaires</a>
            <a href="admin_salaire.php" class="d-flex align-items-center gap-2 px-3 py-2 rounded-3 mb-1 text-decoration-none fw-medium" style="background: rgba(212, 175, 55, 0.15); color: #D4AF37; border-left: 3px solid #D4AF37; font-size: 0.875rem;"><i class="fas fa-coins" style="width: 20px; text-align: center;"></i> Salaires</a>
            <a href="admin_generer_paie.php" class="d-flex align-items-center gap-2 px-3 py-2 rounded-3 mb-1 text-decoration-none fw-medium" style="color: rgba(255,255,255,0.65); font-size: 0.875rem;"><i class="fas fa-file-invoice" style="width: 20px; text-align: center;"></i> Fiches de paie</a>
            <a href="admin_parametres_paie.php" class="d-flex align-items-center gap-2 px-3 py-2 rounded-3 mb-1 text-decoration-none fw-medium" style="color: rgba(255,255,255,0.65); font-size: 0.875rem;"><i class="fas fa-cog" style="width: 20px; text-align: center;"></i> Paramètres</a>
            <a href="admin_horaires_travail.php" class="d-flex align-items-center gap-2 px-3 py-2 rounded-3 mb-1 text-decoration-none fw-medium" style="color: rgba(255,255,255,0.65); font-size: 0.875rem;"><i class="fas fa-clock" style="width: 20px; text-align: center;"></i> Horaires</a>
            <a href="recus.php" class="d-flex align-items-center gap-2 px-3 py-2 rounded-3 mb-1 text-decoration-none fw-medium" style="color: rgba(255,255,255,0.65); font-size: 0.875rem;"><i class="fas fa-receipt" style="width: 20px; text-align: center;"></i> Reçus</a>
        </nav>

        <div class="p-3 border-top border-white border-opacity-10">
            <a href="logout.php" class="d-flex align-items-center gap-2 px-3 py-2 rounded-3 text-decoration-none fw-medium" style="color: #FCA5A5; font-size: 0.875rem;"><i class="fas fa-sign-out-alt" style="width: 20px; text-align: center;"></i> Déconnexion</a>
        </div>
    </aside>

    <!-- CONTENU PRINCIPAL -->
    <main class="flex-grow-1" style="min-width: 0;">
        <div class="p-3 p-lg-4">

            <!-- TOP BAR -->
            <div class="d-flex justify-content-between align-items-center flex-wrap gap-3 mb-4">
                <div class="d-flex align-items-center gap-3">
                    <button class="btn d-lg-none border-0 p-2" type="button"
                            data-bs-toggle="offcanvas" data-bs-target="#sidebarMobile"
                            style="background: white; box-shadow: 0 2px 10px rgba(0,0,0,0.08);">
                        <i class="fas fa-bars" style="color: #0A2540; font-size: 1.2rem;"></i>
                    </button>
                    <div>
                        <h4 class="fw-black mb-1" style="font-family: 'Playfair Display', serif; color: #0A2540;">
                            <i class="fas fa-coins me-2" style="color: #D4AF37;"></i>
                            Gestion des Salaires
                            <span class="badge rounded-pill ms-2" style="background: linear-gradient(135deg, #D4AF37 0%, #B8941F 100%); color: white; font-size: 0.65rem; padding: 5px 12px;"><?= htmlspecialchars($role_libelle) ?></span>
                        </h4>
                        <p class="text-secondary small mb-0">
                            <i class="fas fa-clock me-1" style="color: #D4AF37;"></i>
                            <span id="currentDateTime"></span>
                        </p>
                    </div>
                </div>

                <a href="logout.php"
                   class="btn btn-sm rounded-pill fw-semibold"
                   style="background: rgba(220, 38, 38, 0.08); color: #DC2626; border: 1px solid rgba(220, 38, 38, 0.15); padding: 8px 18px;">
                    <i class="fas fa-sign-out-alt me-1"></i> Déconnexion
                </a>
            </div>

            <!-- MESSAGES -->
            <?php if ($message): ?>
                <div class="alert alert-<?= $message_type === 'success' ? 'success' : 'danger' ?> alert-dismissible fade show rounded-4 border-0 shadow-sm" role="alert">
                    <i class="fas <?= $message_type === 'success' ? 'fa-check-circle' : 'fa-exclamation-circle' ?> me-1"></i>
                    <?= htmlspecialchars($message) ?>
                    <button type="button" class="btn-close" data-bs-dismiss="alert"></button>
                </div>
            <?php endif; ?>

            <!-- STATISTIQUES -->
            <div class="row g-3 mb-4">
                <div class="col-6 col-lg-3">
                    <div class="card border-0 rounded-4 shadow-sm p-3 h-100 text-center" style="border-top: 4px solid #6366F1 !important; cursor: pointer;" onclick="window.location='admin_salaire.php'">
                        <div class="d-flex justify-content-center mb-2">
                            <div class="d-flex align-items-center justify-content-center rounded-3"
                                 style="width: 48px; height: 48px; background: rgba(99, 102, 241, 0.12); color: #4F46E5; font-size: 1.3rem;">
                                <i class="fas fa-file-invoice"></i>
                            </div>
                        </div>
                        <div class="fw-black" style="font-size: 1.5rem; color: #4F46E5;"><?= $stats['total'] ?></div>
                        <div class="small text-secondary fw-semibold">Total salaires</div>
                    </div>
                </div>
                <div class="col-6 col-lg-3">
                    <div class="card border-0 rounded-4 shadow-sm p-3 h-100 text-center" style="border-top: 4px solid #10B981 !important; cursor: pointer;" onclick="window.location='admin_salaire.php?statut=PAYE'">
                        <div class="d-flex justify-content-center mb-2">
                            <div class="d-flex align-items-center justify-content-center rounded-3"
                                 style="width: 48px; height: 48px; background: rgba(16, 185, 129, 0.12); color: #059669; font-size: 1.3rem;">
                                <i class="fas fa-check-circle"></i>
                            </div>
                        </div>
                        <div class="fw-black" style="font-size: 1.5rem; color: #059669;"><?= $stats['payes'] ?></div>
                        <div class="small text-secondary fw-semibold">Payés</div>
                    </div>
                </div>
                <div class="col-6 col-lg-3">
                    <div class="card border-0 rounded-4 shadow-sm p-3 h-100 text-center" style="border-top: 4px solid #F59E0B !important; cursor: pointer;" onclick="window.location='admin_salaire.php?statut=PARTIEL'">
                        <div class="d-flex justify-content-center mb-2">
                            <div class="d-flex align-items-center justify-content-center rounded-3"
                                 style="width: 48px; height: 48px; background: rgba(245, 158, 11, 0.12); color: #D97706; font-size: 1.3rem;">
                                <i class="fas fa-hourglass-half"></i>
                            </div>
                        </div>
                        <div class="fw-black" style="font-size: 1.5rem; color: #D97706;"><?= $stats['partiels'] ?></div>
                        <div class="small text-secondary fw-semibold">Partiels</div>
                    </div>
                </div>
                <div class="col-6 col-lg-3">
                    <div class="card border-0 rounded-4 shadow-sm p-3 h-100 text-center" style="border-top: 4px solid #EF4444 !important; cursor: pointer;" onclick="window.location='admin_salaire.php?statut=EN_ATTENTE'">
                        <div class="d-flex justify-content-center mb-2">
                            <div class="d-flex align-items-center justify-content-center rounded-3"
                                 style="width: 48px; height: 48px; background: rgba(239, 68, 68, 0.12); color: #DC2626; font-size: 1.3rem;">
                                <i class="fas fa-clock"></i>
                            </div>
                        </div>
                        <div class="fw-black" style="font-size: 1.5rem; color: #DC2626;"><?= $stats['non_payes'] ?></div>
                        <div class="small text-secondary fw-semibold">En attente</div>
                    </div>
                </div>
            </div>

            <div class="row g-3 mb-4">
                <div class="col-md-4">
                    <div class="card border-0 rounded-4 shadow-sm p-3 h-100 text-center" style="border-top: 4px solid #8B5CF6 !important;">
                        <div class="fw-black" style="font-size: 1.2rem; color: #8B5CF6;"><?= number_format($total_masse_salariale, 0, ',', ' ') ?> FCFA</div>
                        <div class="small text-secondary fw-semibold">Masse salariale</div>
                    </div>
                </div>
                <div class="col-md-4">
                    <div class="card border-0 rounded-4 shadow-sm p-3 h-100 text-center" style="border-top: 4px solid #06B6D4 !important;">
                        <div class="fw-black" style="font-size: 1.2rem; color: #06B6D4;"><?= number_format($total_paye, 0, ',', ' ') ?> FCFA</div>
                        <div class="small text-secondary fw-semibold">Total versé</div>
                    </div>
                </div>
                <?php if ($total_heures > 0): ?>
                <div class="col-md-4">
                    <div class="card border-0 rounded-4 shadow-sm p-3 h-100 text-center" style="border-top: 4px solid #F472B6 !important;">
                        <div class="fw-black" style="font-size: 1.2rem; color: #F472B6;"><?= number_format($total_heures, 1, ',', ' ') ?> h</div>
                        <div class="small text-secondary fw-semibold">Heures totales</div>
                    </div>
                </div>
                <?php endif; ?>
            </div>

            <!-- FILTRES -->
            <div class="card border-0 rounded-4 shadow-sm mb-4">
                <div class="card-body p-4">
                    <h6 class="fw-bold mb-3" style="color: #0A2540;">
                        <i class="fas fa-filter me-2" style="color: #D4AF37;"></i> Filtres
                    </h6>
                    <form method="GET" class="row g-3">
                        <div class="col-md-3">
                            <label class="form-label fw-semibold small">Recherche</label>
                            <input type="text" name="search" class="form-control rounded-3" placeholder="Nom, prénom..." value="<?= htmlspecialchars($search) ?>">
                        </div>
                        <div class="col-md-2">
                            <label class="form-label fw-semibold small">Mois</label>
                            <select name="mois" class="form-select rounded-3">
                                <option value="">Tous</option>
                                <?php foreach ($mois_liste as $num => $nom): ?>
                                    <option value="<?= $num ?>" <?= $f_mois == $num ? 'selected' : '' ?>><?= $nom ?></option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                        <div class="col-md-2">
                            <label class="form-label fw-semibold small">Année</label>
                            <select name="annee" class="form-select rounded-3">
                                <option value="">Toutes</option>
                                <?php foreach ($annees_disponibles as $a): ?>
                                    <option value="<?= $a ?>" <?= $f_annee == $a ? 'selected' : '' ?>><?= $a ?></option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                        <div class="col-md-2">
                            <label class="form-label fw-semibold small">Statut</label>
                            <select name="statut" class="form-select rounded-3">
                                <option value="">Tous</option>
                                <option value="PAYE" <?= $f_statut === 'PAYE' ? 'selected' : '' ?>>Payé</option>
                                <option value="PARTIEL" <?= $f_statut === 'PARTIEL' ? 'selected' : '' ?>>Partiel</option>
                                <option value="EN_ATTENTE" <?= $f_statut === 'EN_ATTENTE' ? 'selected' : '' ?>>En attente</option>
                            </select>
                        </div>
                        <div class="col-md-2">
                            <label class="form-label fw-semibold small">Type</label>
                            <select name="type_employe" class="form-select rounded-3">
                                <option value="">Tous</option>
                                <option value="enseignant" <?= $f_type === 'enseignant' ? 'selected' : '' ?>>Enseignant</option>
                                <option value="personnel" <?= $f_type === 'personnel' ? 'selected' : '' ?>>Personnel</option>
                            </select>
                        </div>
                        <div class="col-md-12 d-flex gap-2 flex-wrap">
                            <button type="submit" class="btn rounded-pill fw-semibold px-4"
                                    style="background: linear-gradient(135deg, #D4AF37 0%, #B8941F 100%); color: white; border: none;">
                                <i class="fas fa-filter me-1"></i> Filtrer
                            </button>
                            <a href="admin_salaire.php" class="btn rounded-pill fw-semibold px-4"
                               style="background: #94a3b8; color: white; border: none;">
                                <i class="fas fa-times me-1"></i> Réinitialiser
                            </a>
                        </div>
                    </form>
                </div>
            </div>

            <!-- LISTE DES SALAIRES -->
            <div class="card border-0 rounded-4 shadow-sm">
                <div class="card-body p-4">
                    <div class="d-flex justify-content-between align-items-center mb-3 flex-wrap gap-2">
                        <h6 class="fw-bold mb-0" style="color: #0A2540;">
                            <i class="fas fa-list me-2" style="color: #D4AF37;"></i>
                            Liste des salaires
                            <span class="badge rounded-pill ms-2" style="background: rgba(10, 37, 64, 0.08); color: #0A2540; font-size: 0.7rem; padding: 5px 12px;"><?= $total_salaires ?></span>
                        </h6>
                        <div class="d-flex gap-2 flex-wrap">
                            <a href="admin_parametres_paie.php" class="btn btn-sm rounded-pill fw-semibold"
                               style="background: #1E3A8A; color: white; border: none; padding: 8px 16px;">
                                <i class="fas fa-cog me-1"></i> Paramètres
                            </a>
                            <a href="admin_horaires_travail.php" class="btn btn-sm rounded-pill fw-semibold"
                               style="background: #0ea5e9; color: white; border: none; padding: 8px 16px;">
                                <i class="fas fa-clock me-1"></i> Horaires
                            </a>
                            <button class="btn btn-sm rounded-pill fw-semibold"
                                    style="background: #8B5CF6; color: white; border: none; padding: 8px 16px;"
                                    onclick="window.print()">
                                <i class="fas fa-print me-1"></i> Imprimer
                            </button>
                            <button class="btn btn-sm rounded-pill fw-semibold"
                                    style="background: linear-gradient(135deg, #D4AF37 0%, #B8941F 100%); color: white; border: none; padding: 8px 16px;"
                                    onclick="openModal('addModal')">
                                <i class="fas fa-plus me-1"></i> Nouveau salaire
                            </button>
                        </div>
                    </div>

                    <?php if (empty($salaires)): ?>
                        <div class="text-center py-5 text-secondary">
                            <i class="fas fa-coins" style="font-size: 2.5rem; color: #CBD5E1;"></i>
                            <h6 class="mt-3 fw-bold" style="color: #0A2540;">Aucun salaire enregistré</h6>
                            <p class="small mb-0">Cliquez sur "Nouveau salaire" pour commencer</p>
                        </div>
                    <?php else: ?>
                        <div class="table-responsive">
                            <table class="table table-hover align-middle mb-0">
                                <thead>
                                    <tr>
                                        <th class="text-uppercase small fw-bold text-secondary" style="font-size: 0.7rem;">Employé</th>
                                        <th class="text-uppercase small fw-bold text-secondary" style="font-size: 0.7rem;">Type</th>
                                        <th class="text-uppercase small fw-bold text-secondary" style="font-size: 0.7rem;">Catégorie</th>
                                        <th class="text-uppercase small fw-bold text-secondary" style="font-size: 0.7rem;">Période</th>
                                        <th class="text-uppercase small fw-bold text-secondary text-end" style="font-size: 0.7rem;">Heures</th>
                                        <th class="text-uppercase small fw-bold text-secondary text-end" style="font-size: 0.7rem;">Montant</th>
                                        <th class="text-uppercase small fw-bold text-secondary text-end" style="font-size: 0.7rem;">Salaire net</th>
                                        <th class="text-uppercase small fw-bold text-secondary text-end" style="font-size: 0.7rem;">Payé</th>
                                        <th class="text-uppercase small fw-bold text-secondary" style="font-size: 0.7rem;">Statut</th>
                                        <th class="text-uppercase small fw-bold text-secondary text-end" style="font-size: 0.7rem;">Actions</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    <?php foreach ($salaires as $s): ?>
                                        <tr>
                                            <td>
                                                <strong style="color: #0A2540;"><?= htmlspecialchars(getEmployeNom($s)) ?></strong>
                                                <?php if (!empty($s['created_at'])): ?>
                                                    <br><small class="text-secondary" style="font-size: 0.68rem;">Créé: <?= formatDate($s['created_at']) ?></small>
                                                <?php endif; ?>
                                            </td>
                                            <td>
                                                <span class="badge-type-emp">
                                                    <?= $s['type_employe'] === 'enseignant' ? '👨‍🏫 Enseignant' : '👔 Personnel' ?>
                                                </span>
                                            </td>
                                            <td>
                                                <?php if ($s['type_employe'] === 'enseignant'): ?>
                                                    <span class="badge-categorie <?= $s['type_enseignant'] ?? 'fixe' ?>">
                                                        <?= getTypeEnseignantLabel($s['type_enseignant'] ?? 'fixe') ?>
                                                    </span>
                                                <?php else: ?>
                                                    <span class="text-secondary small">-</span>
                                                <?php endif; ?>
                                            </td>
                                            <td>
                                                <strong style="color: #0A2540;"><?= $mois_liste[$s['mois']] ?? $s['mois'] ?></strong>
                                                <br><small class="text-secondary" style="font-size: 0.68rem;"><?= $s['annee'] ?></small>
                                            </td>
                                            <td class="text-end text-secondary small"><?= number_format($s['heures_travaillees'] ?? 0, 1, ',', ' ') ?></td>
                                            <td class="text-end text-secondary small"><?= number_format($s['montant'], 0, ',', ' ') ?></td>
                                            <td class="text-end"><strong style="color: #0A2540;"><?= number_format($s['salaire_net'], 0, ',', ' ') ?></strong></td>
                                            <td class="text-end text-secondary small"><?= number_format($s['montant_paye'] ?? 0, 0, ',', ' ') ?></td>
                                            <td>
                                                <span class="badge-statut-sal <?= $s['statut'] ?>">
                                                    <?php if ($s['statut'] === 'PAYE') echo '✅ Payé';
                                                    elseif ($s['statut'] === 'PARTIEL') echo '⏳ Partiel';
                                                    else echo '⭕ En attente'; ?>
                                                </span>
                                            </td>
                                            <td>
                                                <div class="d-flex gap-1 justify-content-end flex-wrap">
                                                    <?php if ($s['statut'] !== 'PAYE'): ?>
                                                        <button type="button"
                                                                class="btn btn-sm rounded-circle d-flex align-items-center justify-content-center"
                                                                style="width: 34px; height: 34px; background: #DBEAFE; color: #2563EB; border: none;"
                                                                onclick="openPayModal(<?= $s['id_salaire'] ?>, <?= $s['reste'] ?>)"
                                                                title="Payer">
                                                            <i class="fas fa-hand-holding-usd"></i>
                                                        </button>
                                                    <?php endif; ?>
                                                    <a href="admin_salaire.php?action=edit&id=<?= $s['id_salaire'] ?>"
                                                       class="btn btn-sm rounded-circle d-flex align-items-center justify-content-center"
                                                       style="width: 34px; height: 34px; background: #FEF3C7; color: #92400E; border: none;"
                                                       title="Modifier">
                                                        <i class="fas fa-edit"></i>
                                                    </a>
                                                    <a href="admin_salaire.php?delete=<?= $s['id_salaire'] ?>"
                                                       class="btn btn-sm rounded-circle d-flex align-items-center justify-content-center"
                                                       style="width: 34px; height: 34px; background: #FEE2E2; color: #DC2626; border: none;"
                                                       onclick="return confirm('Confirmer la suppression ?')"
                                                       title="Supprimer">
                                                        <i class="fas fa-trash"></i>
                                                    </a>
                                                    <a href="generate_payslip.php?id_salaire=<?= $s['id_salaire'] ?>" target="_blank"
                                                       class="btn btn-sm rounded-circle d-flex align-items-center justify-content-center"
                                                       style="width: 34px; height: 34px; background: #DCFCE7; color: #059669; border: none;"
                                                       title="Fiche de paie">
                                                        <i class="fas fa-file-invoice"></i>
                                                    </a>
                                                </div>
                                            </td>
                                        </tr>
                                    <?php endforeach; ?>
                                </tbody>
                            </table>
                        </div>
                    <?php endif; ?>
                </div>
            </div>

            <div class="text-center text-secondary py-4 mt-4 border-top">
                <small>&copy; <?= date('Y') ?> Centre Scolaire Henri Asnath — Tous droits réservés</small>
            </div>
        </div>
    </main>
</div>

<!-- MODAL AJOUT/MODIFICATION -->
<div class="modal fade" id="addModal" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog modal-lg modal-dialog-centered">
        <div class="modal-content border-0 rounded-4 shadow-lg" style="border-top: 5px solid #D4AF37 !important;">
            <div class="modal-header border-bottom" style="border-color: #E2E8F0 !important;">
                <h5 class="modal-title fw-black" style="font-family: 'Playfair Display', serif; color: #0A2540;">
                    <i class="fas <?= $edit_salaire ? 'fa-edit' : 'fa-plus-circle' ?> me-2" style="color: #D4AF37;"></i>
                    <?= $edit_salaire ? 'Modifier le salaire' : 'Nouveau salaire' ?>
                </h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
            </div>
            <form method="POST" action="admin_salaire.php" id="salaireForm">
                <div class="modal-body p-4">
                    <input type="hidden" name="action" value="<?= $edit_salaire ? 'edit' : 'add' ?>">
                    <input type="hidden" name="id_salaire" value="<?= $edit_salaire['id_salaire'] ?? 0 ?>">

                    <div class="row g-3">
                        <div class="col-12">
                            <label class="form-label fw-semibold small">Employé <i class="fas fa-info-circle" style="color: #94a3b8;"></i></label>
                            <select name="id_utilisateur" id="select_utilisateur" class="form-select rounded-3" onchange="chargerNomUtilisateur()">
                                <option value="0">-- Selectionner un employé --</option>
                                <?php if (!empty($utilisateurs)): ?>
                                    <?php foreach ($utilisateurs as $u): ?>
                                        <?php
                                            $id_option              = (int)($u['id_employe'] ?? 0);
                                            $type_option            = $u['type_employe'] ?? 'personnel';
                                            $type_enseignant_option = $u['type_enseignant'] ?? 'fixe';
                                            $salaire_base_option    = (float)($u['salaire_base'] ?? 0);
                                            $niveau_libelle         = $u['niveau_libelle'] ?? '';
                                        ?>
                                        <option value="<?= $id_option ?>"
                                            data-nom="<?= htmlspecialchars($u['nom'] ?? '') ?>"
                                            data-prenom="<?= htmlspecialchars($u['prenom'] ?? '') ?>"
                                            data-type="<?= htmlspecialchars($type_option) ?>"
                                            data-type-enseignant="<?= htmlspecialchars($type_enseignant_option) ?>"
                                            data-salaire-base="<?= htmlspecialchars((string)$salaire_base_option) ?>"
                                            <?= ($edit_salaire['id_utilisateur'] ?? 0) == $id_option ? 'selected' : '' ?>>
                                            <?= htmlspecialchars(($u['nom'] ?? '') . ' ' . ($u['prenom'] ?? '') . ' (' . $type_option . ')' . ($niveau_libelle ? ' - ' . $niveau_libelle : '')) ?>
                                        </option>
                                    <?php endforeach; ?>
                                <?php else: ?>
                                    <option value="0" disabled style="color:red;">⚠️ Aucun employé trouvé</option>
                                <?php endif; ?>
                            </select>
                            <small class="text-secondary" style="font-size: 0.72rem;">Sélectionnez un employé existant pour pré-remplir automatiquement les champs.</small>
                        </div>

                        <div class="col-md-6">
                            <label class="form-label fw-semibold small">Nom <?php if (empty($edit_salaire['id_utilisateur'] ?? 0)): ?><span class="text-danger">*</span><?php endif; ?></label>
                            <input type="text" name="nom_employe" id="nom_employe" class="form-control rounded-3"
                                   value="<?= htmlspecialchars($edit_salaire['nom_employe'] ?? '') ?>" placeholder="Nom de l'employé">
                        </div>
                        <div class="col-md-6">
                            <label class="form-label fw-semibold small">Prénom <?php if (empty($edit_salaire['id_utilisateur'] ?? 0)): ?><span class="text-danger">*</span><?php endif; ?></label>
                            <input type="text" name="prenom_employe" id="prenom_employe" class="form-control rounded-3"
                                   value="<?= htmlspecialchars($edit_salaire['prenom_employe'] ?? '') ?>" placeholder="Prénom de l'employé">
                        </div>

                        <div class="col-md-6">
                            <label class="form-label fw-semibold small">Type d'employé <span class="text-danger">*</span></label>
                            <select name="type_employe" id="type_employe" class="form-select rounded-3" required onchange="toggleEnseignantFields()">
                                <option value="enseignant" <?= ($edit_salaire['type_employe'] ?? '') === 'enseignant' ? 'selected' : '' ?>>👨‍🏫 Enseignant</option>
                                <option value="personnel" <?= ($edit_salaire['type_employe'] ?? '') === 'personnel' ? 'selected' : '' ?>>👔 Personnel</option>
                            </select>
                        </div>

                        <div class="col-md-6" id="type_enseignant_group">
                            <label class="form-label fw-semibold small">Type d'enseignant <span class="text-danger">*</span></label>
                            <select name="type_enseignant" id="type_enseignant" class="form-select rounded-3" required onchange="toggleHeuresFields(); calculerSalaire()">
                                <option value="fixe" <?= (($edit_salaire['type_enseignant'] ?? 'fixe') === 'fixe') ? 'selected' : '' ?>>📌 Permanent — salaire mensuel</option>
                                <option value="prestataire" <?= (($edit_salaire['type_enseignant'] ?? '') === 'prestataire' || ($edit_salaire['type_enseignant'] ?? '') === 'vacataire') ? 'selected' : '' ?>>📄 Prestataire — paiement à l'heure</option>
                            </select>
                        </div>

                        <div class="col-md-6">
                            <label class="form-label fw-semibold small">Mois <span class="text-danger">*</span></label>
                            <select name="mois" id="mois_select" class="form-select rounded-3" required>
                                <?php foreach ($mois_liste as $num => $nom): ?>
                                    <option value="<?= $num ?>" <?= ($edit_salaire['mois'] ?? date('m')) == $num ? 'selected' : '' ?>><?= $nom ?></option>
                                <?php endforeach; ?>
                            </select>
                        </div>

                        <div class="col-md-6">
                            <label class="form-label fw-semibold small">Année <span class="text-danger">*</span></label>
                            <select name="annee" id="annee_select" class="form-select rounded-3" required>
                                <?php foreach ($annees_disponibles as $a): ?>
                                    <option value="<?= $a ?>" <?= ($edit_salaire['annee'] ?? date('Y')) == $a ? 'selected' : '' ?>><?= $a ?></option>
                                <?php endforeach; ?>
                            </select>
                        </div>

                        <div class="col-md-6" id="heures_group" style="display: none;">
                            <label class="form-label fw-semibold small">Heures travaillées <span class="text-danger">*</span></label>
                            <input type="number" name="heures_travaillees" step="0.5" class="form-control rounded-3"
                                   value="<?= htmlspecialchars($edit_salaire['heures_travaillees'] ?? '0') ?>"
                                   placeholder="20" id="heures_input" oninput="calculerSalaire()">
                        </div>

                        <div class="col-md-6" id="taux_group" style="display: none;">
                            <label class="form-label fw-semibold small">Taux horaire <span class="text-danger">*</span></label>
                            <input type="number" name="taux_horaire" step="0.01" class="form-control rounded-3"
                                   value="<?= htmlspecialchars($edit_salaire['taux_horaire'] ?? '0') ?>"
                                   placeholder="2500" id="taux_input" oninput="calculerSalaire()">
                        </div>

                        <div class="col-md-6" id="montant_group">
                            <label class="form-label fw-semibold small">Montant brut <span class="text-danger">*</span></label>
                            <input type="number" name="montant" step="0.01" class="form-control rounded-3"
                                   value="<?= htmlspecialchars($edit_salaire['montant'] ?? '0') ?>"
                                   placeholder="250000" id="montant_input" oninput="calculerSalaire()">
                            <small class="text-secondary" style="font-size: 0.72rem;" id="montant_hint">Salaire mensuel</small>
                        </div>

                        <div class="col-md-4">
                            <label class="form-label fw-semibold small">Primes</label>
                            <input type="number" name="primes" step="0.01" class="form-control rounded-3"
                                   value="<?= htmlspecialchars($edit_salaire['primes'] ?? '0') ?>" placeholder="0" id="primes_input" oninput="calculerSalaire()">
                        </div>

                        <div class="col-md-4">
                            <label class="form-label fw-semibold small">Retenues</label>
                            <input type="number" name="retenues" step="0.01" class="form-control rounded-3"
                                   value="<?= htmlspecialchars($edit_salaire['retenues'] ?? '0') ?>" placeholder="0" id="retenues_input" oninput="calculerSalaire()">
                        </div>

                        <div class="col-md-4">
                            <label class="form-label fw-semibold small">Montant déjà versé</label>
                            <input type="number" name="montant_paye" step="0.01" class="form-control rounded-3"
                                   value="<?= htmlspecialchars($edit_salaire['montant_paye'] ?? '0') ?>" placeholder="0" id="montant_paye_input" oninput="calculerSalaire()">
                        </div>

                        <div class="col-md-6">
                            <label class="form-label fw-semibold small">Date de paiement</label>
                            <input type="datetime-local" name="date_paiement" class="form-control rounded-3"
                                   value="<?= htmlspecialchars($edit_salaire['date_paiement'] ?? date('Y-m-d\TH:i')) ?>">
                        </div>

                        <div class="col-12">
                            <div class="form-check p-3 rounded-3" style="background: #F8FAFC; border: 1px solid #E2E8F0;">
                                <input type="checkbox" class="form-check-input" name="auto_presence" id="auto_presence" value="1"
                                       <?= isset($edit_salaire) ? '' : 'checked' ?>>
                                <label class="form-check-label fw-semibold small ms-2" for="auto_presence">
                                    <i class="fas fa-robot me-1" style="color: #2563EB;"></i>
                                    Calculer automatiquement depuis les présences
                                </label>
                            </div>
                        </div>

                        <div class="col-12">
                            <div class="p-3 rounded-3" style="background: #F8FAFC; border: 1px solid #E2E8F0;">
                                <div class="d-flex flex-wrap justify-content-between gap-2">
                                    <span><strong>💰 Net à payer :</strong> <span id="salaire_net_display" style="color: #0A2540; font-size: 1.1rem; font-weight: 700;">0</span> FCFA</span>
                                    <span><strong>📊 Reste à verser :</strong> <span id="reste_display_form" style="color: #DC2626; font-size: 1.1rem; font-weight: 700;">0</span> FCFA</span>
                                    <span><strong>📌 Statut :</strong> <span id="statut_display" class="fw-bold">EN_ATTENTE</span></span>
                                </div>
                            </div>
                        </div>
                    </div>
                </div>
                <div class="modal-footer border-top" style="border-color: #E2E8F0 !important;">
                    <button type="button" class="btn rounded-pill fw-semibold px-4"
                            data-bs-dismiss="modal"
                            style="background: #94a3b8; color: white; border: none;">
                        <i class="fas fa-times me-1"></i> Annuler
                    </button>
                    <button type="submit" class="btn rounded-pill fw-semibold px-4"
                            style="background: linear-gradient(135deg, #D4AF37 0%, #B8941F 100%); color: white; border: none;">
                        <i class="fas fa-save me-1"></i> <?= $edit_salaire ? 'Enregistrer les modifications' : 'Créer le salaire' ?>
                    </button>
                </div>
            </form>
        </div>
    </div>
</div>

<!-- MODAL PAIEMENT -->
<div class="modal fade" id="payModal" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered">
        <div class="modal-content border-0 rounded-4 shadow-lg" style="border-top: 5px solid #10B981 !important;">
            <div class="modal-header border-bottom" style="border-color: #E2E8F0 !important;">
                <h5 class="modal-title fw-black" style="font-family: 'Playfair Display', serif; color: #0A2540;">
                    <i class="fas fa-hand-holding-usd me-2" style="color: #10B981;"></i>
                    Enregistrer un paiement
                </h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
            </div>
            <form method="POST" action="admin_salaire.php">
                <div class="modal-body p-4">
                    <input type="hidden" name="action" value="pay">
                    <input type="hidden" name="id_salaire" id="pay_id">

                    <div class="mb-3">
                        <label class="form-label fw-semibold small">Reste à payer</label>
                        <div class="p-3 rounded-3 text-center fw-bold" style="background: #FEE2E2; color: #DC2626; font-size: 1.4rem;">
                            <span id="reste_display">0</span> FCFA
                        </div>
                    </div>

                    <div class="mb-3">
                        <label class="form-label fw-semibold small">Montant à payer <span class="text-danger">*</span></label>
                        <input type="number" name="montant_paiement" id="pay_montant" class="form-control rounded-3" step="0.01" required placeholder="0" min="1" oninput="updatePayInfo(this.value)">
                    </div>

                    <div>
                        <label class="form-label fw-semibold small">Date de paiement</label>
                        <input type="datetime-local" name="date_paiement" class="form-control rounded-3" value="<?= date('Y-m-d\TH:i') ?>">
                    </div>
                </div>
                <div class="modal-footer border-top" style="border-color: #E2E8F0 !important;">
                    <button type="button" class="btn rounded-pill fw-semibold px-4"
                            data-bs-dismiss="modal"
                            style="background: #94a3b8; color: white; border: none;">
                        <i class="fas fa-times me-1"></i> Annuler
                    </button>
                    <button type="submit" class="btn rounded-pill fw-semibold px-4"
                            style="background: #10B981; color: white; border: none;">
                        <i class="fas fa-check me-1"></i> Valider le paiement
                    </button>
                </div>
            </form>
        </div>
    </div>
</div>

<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/js/bootstrap.bundle.min.js"></script>

<script>
// ===== DATE ET HEURE EN TEMPS RÉEL =====
function updateDateTime() {
    const now = new Date();
    const options = { day: '2-digit', month: '2-digit', year: 'numeric', hour: '2-digit', minute: '2-digit', second: '2-digit' };
    const span = document.getElementById('currentDateTime');
    if (span) span.textContent = now.toLocaleDateString('fr-FR', options);
}
setInterval(updateDateTime, 1000);
updateDateTime();

// ===== MODALS BOOTSTRAP =====
const addModalEl = document.getElementById('addModal');
const addModal = new bootstrap.Modal(addModalEl);
const payModalEl = document.getElementById('payModal');
const payModal = new bootstrap.Modal(payModalEl);

function openModal(id) {
    if (id === 'addModal') {
        toggleEnseignantFields();
        setTimeout(calculerSalaire, 100);
        addModal.show();
    }
}

function openPayModal(id, reste) {
    document.getElementById('pay_id').value = id;
    document.getElementById('reste_display').textContent = Number(reste).toLocaleString('fr-FR');
    document.getElementById('pay_montant').value = reste;
    document.getElementById('pay_montant').max = reste;
    payModal.show();
}

function updatePayInfo(value) {
    const resteDisplay = document.getElementById('reste_display');
    const reste = parseFloat(resteDisplay.textContent.replace(/\s/g, '').replace(',', '.')) || 0;
    const paye = parseFloat(value) || 0;
    if (paye > reste) {
        document.getElementById('pay_montant').value = reste;
    }
}

function chargerNomUtilisateur() {
    const select = document.getElementById('select_utilisateur');
    if (!select) return;
    const selected = select.options[select.selectedIndex];
    const id = select.value;
    if (id > 0 && selected) {
        document.getElementById('nom_employe').value = selected.dataset.nom || '';
        document.getElementById('prenom_employe').value = selected.dataset.prenom || '';
        const type = selected.dataset.type || 'personnel';
        const typeEnseignant = (selected.dataset.typeEnseignant || 'fixe') === 'vacataire' ? 'prestataire' : (selected.dataset.typeEnseignant || 'fixe');
        const salaireBase = parseNumber(selected.dataset.salaireBase || 0);

        document.getElementById('type_employe').value = type;
        if (type === 'enseignant') {
            document.getElementById('type_enseignant').value = typeEnseignant;
            if (typeEnseignant === 'prestataire') {
                document.getElementById('heures_input').value = '0';
                document.getElementById('taux_input').value = '0';
            } else {
                document.getElementById('montant_input').value = salaireBase.toFixed(2);
            }
        } else {
            document.getElementById('montant_input').value = salaireBase.toFixed(2);
        }

        document.getElementById('auto_presence').checked = true;
        toggleEnseignantFields();
    }
    calculerSalaire();
}

function parseNumber(value) {
    const cleaned = String(value ?? '').replace(/\s+/g, '').replace(',', '.');
    const num = Number(cleaned);
    return Number.isFinite(num) ? num : 0;
}

function toggleEnseignantFields() {
    const type = document.getElementById('type_employe').value;
    const group = document.getElementById('type_enseignant_group');
    if (type === 'enseignant') {
        group.style.display = 'block';
    } else {
        group.style.display = 'none';
        document.getElementById('type_enseignant').value = 'fixe';
    }
    toggleHeuresFields();
}

function toggleHeuresFields() {
    const type = document.getElementById('type_enseignant').value;
    const heuresGroup = document.getElementById('heures_group');
    const tauxGroup = document.getElementById('taux_group');
    const montantGroup = document.getElementById('montant_group');
    const normalizedType = type === 'vacataire' ? 'prestataire' : type;
    if (normalizedType === 'prestataire') {
        heuresGroup.style.display = 'block';
        tauxGroup.style.display = 'block';
        montantGroup.style.display = 'none';
    } else {
        heuresGroup.style.display = 'none';
        tauxGroup.style.display = 'none';
        montantGroup.style.display = 'block';
    }
    calculerSalaire();
}

function calculerSalaire() {
    const type = document.getElementById('type_enseignant').value;
    let montant = 0;
    const normalizedType = type === 'vacataire' ? 'prestataire' : type;
    if (normalizedType === 'prestataire') {
        const heures = parseNumber(document.getElementById('heures_input').value);
        const taux = parseNumber(document.getElementById('taux_input').value);
        montant = heures * taux;
        document.getElementById('montant_input').value = montant.toFixed(2);
    } else {
        montant = parseNumber(document.getElementById('montant_input').value);
    }

    const primes = parseNumber(document.getElementById('primes_input').value);
    const retenues = parseNumber(document.getElementById('retenues_input').value);
    const montantPaye = parseNumber(document.getElementById('montant_paye_input').value);

    const salaireNet = montant + primes - retenues;
    const reste = salaireNet - montantPaye;

    document.getElementById('salaire_net_display').textContent = salaireNet.toLocaleString('fr-FR');
    document.getElementById('reste_display_form').textContent = reste.toLocaleString('fr-FR');

    let statut = 'EN_ATTENTE';
    if (reste <= 0 && montantPaye > 0) statut = 'PAYE';
    else if (montantPaye > 0 && reste > 0) statut = 'PARTIEL';

    const labels = { 'PAYE': '✅ Payé', 'PARTIEL': '⏳ Partiel', 'EN_ATTENTE': '⭕ En attente' };
    const colors = { 'PAYE': '#22C55E', 'PARTIEL': '#F59E0B', 'EN_ATTENTE': '#EF4444' };
    const display = document.getElementById('statut_display');
    display.textContent = labels[statut] || statut;
    display.style.color = colors[statut] || '#64748B';
}

// ===== INITIALISATION =====
document.addEventListener('DOMContentLoaded', function() {
    toggleEnseignantFields();
    <?php if ($edit_salaire): ?>
    calculerSalaire();
    addModal.show();
    <?php endif; ?>
    chargerNomUtilisateur();
    document.getElementById('select_utilisateur')?.addEventListener('change', chargerNomUtilisateur);
    document.getElementById('type_employe')?.addEventListener('change', toggleEnseignantFields);
    document.getElementById('type_enseignant')?.addEventListener('change', toggleHeuresFields);
});
</script>

</body>
</html>