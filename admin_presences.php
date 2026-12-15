<?php
// admin_presences.php - Scanner QR Code pour les présences
// 1er scan du jour pour un employé = heure d'arrivée
// 2e scan du jour pour le même employé = heure de départ
//
// SPÉCIFICITÉS :
//  - Prestataires : payés à l'heure pleine. Le seuil de tolérance s'applique
//    à CHAQUE heure du cours. Une heure est annulée si l'arrivée dépasse
//    (début de l'heure + tolérance) au sens STRICT (>).
//  - Non-prestataires : horaire dynamique (horaires_travail) + paramètres
//    dynamiques (parametres_paie) selon le niveau ou le rôle.
//
// AUTHENTIFICATION MANUELLE : fallback si caméra/scanner HS.
//  L'employé saisit son matricule + mot de passe.
session_start();

if (!isset($_SESSION['user_id'])) {
    header('Location: login.php');
    exit;
}

require_once 'database.php';

// ===== DÉTERMINER LE TYPE ET LE RÔLE DE L'UTILISATEUR =====
$type_utilisateur = $_SESSION['type_utilisateur'] ?? '';
$user_id = (int)($_SESSION['user_id'] ?? 0);

// Récupérer le rôle depuis la base de données
$role = null;
if ($type_utilisateur === 'utilisateur') {
    $stmt = $pdo->prepare("
        SELECT r.nom_role
        FROM utilisateurs u
        INNER JOIN roles r ON r.id_role = u.id_role
        WHERE u.id_utilisateur = ?
        LIMIT 1
    ");
    $stmt->execute([$user_id]);
    $role = $stmt->fetch(PDO::FETCH_ASSOC);
} elseif ($type_utilisateur === 'personnel') {
    $stmt = $pdo->prepare("
        SELECT r.nom_role
        FROM personnel_administratif p
        INNER JOIN roles r ON r.id_role = p.id_role
        WHERE p.id_personnel = ? AND p.actif = 1
        LIMIT 1
    ");
    $stmt->execute([$user_id]);
    $role = $stmt->fetch(PDO::FETCH_ASSOC);
}

$role_nom = $role['nom_role'] ?? '';
$_SESSION['role_nom'] = $role_nom;

// ===== RÔLES AUTORISÉS =====
$roles_autorises = ['DAF', 'DG', 'DGA', 'PROMOTEUR', 'SUPERVISEUR'];

// ===== VÉRIFICATION DE L'ACCÈS (corrigée) =====
$acces_autorise = in_array($role_nom, $roles_autorises, true);

if (!$acces_autorise) {
    header('Location: acces_refuse.php');
    exit;
}

// ===== RÉCUPÉRATION DE L'UTILISATEUR CONNECTÉ =====
if ($type_utilisateur === 'utilisateur') {
    $stmt = $pdo->prepare("SELECT * FROM utilisateurs WHERE id_utilisateur = ? LIMIT 1");
} else {
    $stmt = $pdo->prepare("SELECT * FROM personnel_administratif WHERE id_personnel = ? AND actif = 1 LIMIT 1");
}
$stmt->execute([$user_id]);
$user = $stmt->fetch(PDO::FETCH_ASSOC) ?: [];

// Variables sidebar
$sidebar_prenom    = $_SESSION['prenom'] ?? ($user['prenom'] ?? '');
$sidebar_nom       = $_SESSION['nom']    ?? ($user['nom']    ?? '');
$sidebar_initiales = strtoupper(substr($sidebar_prenom, 0, 1) . substr($sidebar_nom, 0, 1));
$sidebar_fullname  = trim($sidebar_prenom . ' ' . $sidebar_nom);

// Libellé lisible du rôle
$role_libelle = ucwords(strtolower(str_replace('_', ' ', $role_nom)));

// ============================================================
// ===== FONCTIONS UTILITAIRES =====
// ============================================================

function calculerDureePresence($arrivee, $depart) {
    if(empty($arrivee) || empty($depart)) return 0;
    $arr = new DateTime($arrivee);
    $dep = new DateTime($depart);
    $diff = $dep->getTimestamp() - $arr->getTimestamp();
    return max(0, round($diff / 3600, 2));
}

function calculerRetardDynamique($heure_arrivee, $heure_limite) {
    if(empty($heure_arrivee) || empty($heure_limite)) return 0;
    if($heure_arrivee > $heure_limite) {
        $arr = new DateTime($heure_arrivee);
        $lim = new DateTime($heure_limite);
        return max(0, round(($arr->getTimestamp() - $lim->getTimestamp()) / 60));
    }
    return 0;
}

function determinerStatutDynamique($heure_arrivee, $heure_limite) {
    return ($heure_arrivee > $heure_limite) ? 'RETARD' : 'PRESENT';
}

function getParametresPaie($pdo, $type_employe, $employe) {
    $params = [
        'salaire_fixe'            => 0,
        'penalite_retard_minute'  => 0,
        'seuil_retard_annulation' => 10,
    ];

    try {
        if($type_employe === 'enseignant') {
            $statut_emploi = strtoupper((string)($employe['statut_emploi'] ?? 'PERMANENT'));
            $type_paie = ($statut_emploi === 'PRESTATAIRE') ? 'prestataire' : 'enseignant';

            $stmt = $pdo->prepare("
                SELECT * FROM parametres_paie
                WHERE type_employe = ?
                  AND (id_niveau = ? OR id_niveau IS NULL)
                ORDER BY id_niveau DESC
                LIMIT 1
            ");
            $stmt->execute([$type_paie, $employe['id_niveau'] ?? null]);
            $row = $stmt->fetch();
            if($row) $params = array_merge($params, $row);

        } elseif($type_employe === 'personnel') {
            $stmt = $pdo->prepare("
                SELECT * FROM parametres_paie
                WHERE type_employe = 'personnel'
                  AND (id_role = ? OR id_role IS NULL)
                ORDER BY id_role DESC
                LIMIT 1
            ");
            $stmt->execute([$employe['id_role'] ?? null]);
            $row = $stmt->fetch();
            if($row) $params = array_merge($params, $row);
        }
    } catch (PDOException $e) {}

    return $params;
}

function getHoraireTravail($pdo, $type_employe, $employe) {
    $defaut = ['heure_arrivee' => '07:30:00', 'heure_depart' => '17:00:00'];

    try {
        if($type_employe === 'enseignant') {
            $stmt = $pdo->prepare("
                SELECT * FROM horaires_travail
                WHERE type_cible = 'enseignant' AND id_enseignant = ? AND actif = 1
                ORDER BY id_horaire DESC LIMIT 1
            ");
            $stmt->execute([$employe['id_enseignant']]);
            $row = $stmt->fetch();
            if($row) return ['heure_arrivee' => $row['heure_arrivee'], 'heure_depart' => $row['heure_depart']];

            if(!empty($employe['id_niveau'])) {
                $stmt = $pdo->prepare("
                    SELECT * FROM horaires_travail
                    WHERE type_cible = 'enseignant' AND id_niveau = ? AND id_enseignant IS NULL AND actif = 1
                    ORDER BY id_horaire DESC LIMIT 1
                ");
                $stmt->execute([$employe['id_niveau']]);
                $row = $stmt->fetch();
                if($row) return ['heure_arrivee' => $row['heure_arrivee'], 'heure_depart' => $row['heure_depart']];
            }

        } elseif($type_employe === 'personnel') {
            $stmt = $pdo->prepare("
                SELECT * FROM horaires_travail
                WHERE type_cible = 'personnel' AND id_personnel = ? AND actif = 1
                ORDER BY id_horaire DESC LIMIT 1
            ");
            $stmt->execute([$employe['id_personnel']]);
            $row = $stmt->fetch();
            if($row) return ['heure_arrivee' => $row['heure_arrivee'], 'heure_depart' => $row['heure_depart']];
        }
    } catch (PDOException $e) {}

    return $defaut;
}

function decomposerEnHeuresPleines($heure_debut, $heure_fin) {
    $tranches = [];
    $debut_ts = strtotime($heure_debut);
    $fin_ts   = strtotime($heure_fin);

    $cur = $debut_ts;
    while($cur < $fin_ts) {
        $next = min($cur + 3600, $fin_ts);
        $tranches[] = [
            'debut' => date('H:i:s', $cur),
            'fin'   => date('H:i:s', $next),
        ];
        $cur = $next;
    }
    return $tranches;
}

function calculerHeuresPayeesPrestataire($heure_debut_cours, $heure_fin_cours, $heure_arrivee, $tolerance_minutes) {
    $tranches   = decomposerEnHeuresPleines($heure_debut_cours, $heure_fin_cours);
    $arrivee_ts = strtotime($heure_arrivee);
    $tolerance_s = $tolerance_minutes * 60;

    $heures_payees   = 0;
    $heures_annulees = 0;
    $detail = [];

    foreach($tranches as $t) {
        $debut_ts = strtotime($t['debut']);
        $fin_ts   = strtotime($t['fin']);
        $duree_h  = ($fin_ts - $debut_ts) / 3600;

        if($arrivee_ts < ($debut_ts + $tolerance_s)) {
            $heures_payees += $duree_h;
            $detail[] = [
                'heure'  => substr($t['debut'],0,5) . ' - ' . substr($t['fin'],0,5),
                'statut' => 'PAYEE',
            ];
        } else {
            $heures_annulees += $duree_h;
            $detail[] = [
                'heure'  => substr($t['debut'],0,5) . ' - ' . substr($t['fin'],0,5),
                'statut' => 'ANNULEE',
            ];
        }
    }

    return [
        'heures_payees'   => round($heures_payees, 2),
        'heures_annulees' => round($heures_annulees, 2),
        'detail'          => $detail,
    ];
}

function calculerRetenuePrestataire($resultat_heures, $taux_horaire) {
    return round($resultat_heures['heures_annulees'] * $taux_horaire, 2);
}

function calculerRetenueClassique($retard_minutes, $params_paie) {
    $penalite_par_min = (float)($params_paie['penalite_retard_minute'] ?? 0);
    return round($retard_minutes * $penalite_par_min, 2);
}

/**
 * Vérifie un mot de passe selon plusieurs formats possibles.
 * Compatible password_hash, md5, sha1, et clair (transition).
 */
function verifierMotDePasse($saisi, $hash_stocke) {
    if(empty($hash_stocke)) return false;
    if(password_verify($saisi, $hash_stocke))  return true;
    if(md5($saisi)    === $hash_stocke)        return true;
    if(sha1($saisi)   === $hash_stocke)        return true;
    if($saisi         === $hash_stocke)        return true;
    return false;
}

/**
 * Recherche un employé par matricule ou ID.
 * Tolère actif NULL.
 */
function rechercherEmploye($pdo, $valeur) {
    // Enseignants
    $stmt = $pdo->prepare("
        SELECT *, 'enseignant' AS type_emp
        FROM enseignants
        WHERE (matricule = ? OR id_enseignant = ?)
          AND (actif = 1 OR actif IS NULL)
        LIMIT 1
    ");
    $stmt->execute([$valeur, $valeur]);
    $row = $stmt->fetch();
    if($row) return ['type' => 'enseignant', 'data' => $row];

    // Personnel
    $stmt = $pdo->prepare("
        SELECT *, 'personnel' AS type_emp
        FROM personnel_administratif
        WHERE (matricule = ? OR id_personnel = ?)
          AND (actif = 1 OR actif IS NULL)
        LIMIT 1
    ");
    $stmt->execute([$valeur, $valeur]);
    $row = $stmt->fetch();
    if($row) return ['type' => 'personnel', 'data' => $row];

    return null;
}

// ============================================================
// ===== FONCTION CENTRALE DE TRAITEMENT DU POINTAGE =====
// ============================================================
function traiterPointage($pdo, $type_employe, $id_utilisateur, $superviseur_id, &$message, &$erreur) {
    $date_jour       = date('Y-m-d');
    $heure_actuelle  = date('H:i:s');
    $datetime_actuel = date('Y-m-d H:i:s');

    // --- Récupérer l'employé ---
    if($type_employe === 'enseignant') {
        $stmt = $pdo->prepare("
            SELECT * FROM enseignants 
            WHERE id_enseignant = ? AND (actif = 1 OR actif IS NULL)
        ");
        $stmt->execute([$id_utilisateur]);
        $employe = $stmt->fetch();
    } else {
        $stmt = $pdo->prepare("
            SELECT * FROM personnel_administratif 
            WHERE id_personnel = ? AND (actif = 1 OR actif IS NULL)
        ");
        $stmt->execute([$id_utilisateur]);
        $employe = $stmt->fetch();
    }

    if(!$employe) {
        $erreur = "❌ Employé non trouvé ou inactif.";
        return;
    }

    $nom_complet = htmlspecialchars($employe['prenom'] . ' ' . $employe['nom']);
    $est_prestataire = $type_employe === 'enseignant'
        && isset($employe['statut_emploi'])
        && strtoupper((string)$employe['statut_emploi']) === 'PRESTATAIRE';

    // ============================================================
    // PRESTATAIRE
    // ============================================================
    if($est_prestataire) {
        $jour_semaine = strtoupper([
            'Monday'=>'LUNDI','Tuesday'=>'MARDI','Wednesday'=>'MERCREDI',
            'Thursday'=>'JEUDI','Friday'=>'VENDREDI','Saturday'=>'SAMEDI','Sunday'=>'DIMANCHE'
        ][date('l')] ?? '');

        $stmt = $pdo->query("SELECT id_annee FROM annees_scolaires WHERE active = 1 LIMIT 1");
        $id_annee_active = $stmt->fetch()['id_annee'] ?? 0;

        $stmt = $pdo->prepare("
            SELECT c.id_cours, c.id_creneau, 
                   et.id_classe AS id_classe,
                   c.id_matiere, c.salle,
                   cr.heure_debut, cr.heure_fin, cr.ordre,
                   j.jour_semaine,
                   cl.libelle AS classe_libelle,
                   m.libelle  AS matiere_libelle,
                   et.id_emploi
            FROM emplois_temps_cours c
            JOIN emplois_temps_creneaux cr ON c.id_creneau = cr.id_creneau
            JOIN emplois_temps_jours j     ON cr.id_jour = j.id_jour
            JOIN emplois_temps et          ON j.id_emploi = et.id_emploi
            LEFT JOIN classes cl           ON cl.id_classe = et.id_classe
            LEFT JOIN matieres m           ON c.id_matiere = m.id_matiere
            WHERE c.id_enseignant = ?
              AND j.jour_semaine = ?
              AND et.id_annee = ?
              AND et.est_actif = 1
              AND et.statut IN ('VALIDE_DIRECTEUR','ENVOYE_ENSEIGNANTS')
            ORDER BY cr.heure_debut ASC
        ");
        $stmt->execute([$id_utilisateur, $jour_semaine, $id_annee_active]);
        $cours_du_jour = $stmt->fetchAll();

        if(empty($cours_du_jour)) {
            $erreur = "⚠️ <strong>$nom_complet</strong> n'a aucun cours programmé aujourd'hui ($jour_semaine).";
            return;
        }

        // Cours le plus proche de l'heure actuelle
        $heure_actuelle_ts = strtotime($heure_actuelle);
        $meilleur_cours = null;
        $meilleur_ecart = PHP_INT_MAX;

        foreach($cours_du_jour as $cours) {
            $debut_ts = strtotime($cours['heure_debut']);
            $fin_ts   = strtotime($cours['heure_fin']);

            if($heure_actuelle_ts >= $debut_ts && $heure_actuelle_ts <= $fin_ts) {
                $ecart = 0;
            } elseif($heure_actuelle_ts < $debut_ts) {
                $ecart = $debut_ts - $heure_actuelle_ts;
            } else {
                $ecart = ($heure_actuelle_ts - $fin_ts) + 100000;
            }

            if($ecart < $meilleur_ecart) {
                $meilleur_ecart = $ecart;
                $meilleur_cours = $cours;
            }
        }

        $debut_cours_ts = strtotime($meilleur_cours['heure_debut']);
        $fin_cours_ts   = strtotime($meilleur_cours['heure_fin']);

        if($heure_actuelle_ts < ($debut_cours_ts - 3600)
           || $heure_actuelle_ts > ($fin_cours_ts + 900)) {
            $erreur = "⚠️ <strong>$nom_complet</strong> — Aucun cours à pointer maintenant.<br>"
                    . "Cours le plus proche : <strong>" . htmlspecialchars($meilleur_cours['matiere_libelle'])
                    . "</strong> (" . htmlspecialchars($meilleur_cours['classe_libelle']) . ") "
                    . substr($meilleur_cours['heure_debut'], 0, 5) . " - "
                    . substr($meilleur_cours['heure_fin'], 0, 5) . ".<br>"
                    . "<small class='text-muted'>Pointage autorisé 60 min avant le début et 15 min après la fin.</small>";
            return;
        }

        $params_paie  = getParametresPaie($pdo, 'enseignant', $employe);
        $taux_horaire = (float)($params_paie['salaire_fixe'] ?? 0);
        $tolerance    = (int)($params_paie['seuil_retard_annulation'] ?? 10);

        $stmt = $pdo->prepare("
            SELECT * FROM presences
            WHERE id_utilisateur = ? AND date_jour = ? AND id_cours = ?
        ");
        $stmt->execute([$id_utilisateur, $date_jour, $meilleur_cours['id_cours']]);
        $existant = $stmt->fetch();

        if(!$existant) {
            // ARRIVÉE
            $resultat = calculerHeuresPayeesPrestataire(
                $meilleur_cours['heure_debut'],
                $meilleur_cours['heure_fin'],
                $heure_actuelle,
                $tolerance
            );

            $heures_payees   = $resultat['heures_payees'];
            $heures_annulees = $resultat['heures_annulees'];
            $retenue         = calculerRetenuePrestataire($resultat, $taux_horaire);
            $cours_annule    = ($heures_payees == 0) ? 1 : 0;
            $statut          = ($heures_annulees > 0) ? 'RETARD' : 'PRESENT';
            $retard_minutes  = calculerRetardDynamique($heure_actuelle, $meilleur_cours['heure_debut']);

            $stmt = $pdo->prepare("
                INSERT INTO presences (
                    id_utilisateur, type_employe, date_jour, date_presence,
                    heure_arrivee, minutes_retard, statut, saisi_par,
                    mois, annee, id_cours, id_classe, id_matiere, salle,
                    salaire_base, penalite_minute, seuil_tolerance,
                    retenue, cours_annule, heures_payees, heures_annulees
                ) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
            ");
            $stmt->execute([
                $id_utilisateur, $type_employe, $date_jour, $datetime_actuel,
                $heure_actuelle, $retard_minutes, $statut, $superviseur_id,
                date('m'), date('Y'),
                $meilleur_cours['id_cours'], $meilleur_cours['id_classe'],
                $meilleur_cours['id_matiere'], $meilleur_cours['salle'],
                $params_paie['salaire_fixe'] ?? 0,
                $params_paie['penalite_retard_minute'] ?? 0,
                $tolerance,
                $retenue,
                $cours_annule,
                $heures_payees,
                $heures_annulees
            ]);

            $message = "🟢 <strong>$nom_complet</strong> — Arrivée à " . date('H:i')
                     . "<br><small>Cours : <strong>" . htmlspecialchars($meilleur_cours['matiere_libelle'])
                     . "</strong> (" . htmlspecialchars($meilleur_cours['classe_libelle']) . ") "
                     . substr($meilleur_cours['heure_debut'], 0, 5) . " - "
                     . substr($meilleur_cours['heure_fin'], 0, 5) . "</small>";

            $message .= "<br><small style='display:block;margin-top:6px;'>"
                     . "<strong>Détail des heures :</strong><br>";
            foreach($resultat['detail'] as $d) {
                $icon  = ($d['statut'] === 'PAYEE') ? '✅' : '❌';
                $color = ($d['statut'] === 'PAYEE') ? '#48BB78' : '#FC8181';
                $message .= "<span style='color:$color;'>$icon {$d['heure']} — "
                         . ($d['statut'] === 'PAYEE' ? 'payée' : 'annulée') . "</span><br>";
            }
            $message .= "</small>";

            if($heures_annulees > 0) {
                $message .= "<br><small class='text-danger'>"
                         . "<i class='fas fa-coins'></i> "
                         . number_format($heures_annulees, 1, ',', ' ') . "h annulée(s) — "
                         . "Retenue : " . number_format($retenue, 0, ',', ' ') . " FCFA"
                         . "</small>";
            }

            if($cours_annule) {
                $message .= "<br><small class='text-danger'>"
                         . "<i class='fas fa-exclamation-triangle'></i> "
                         . "<strong>Ce cours est entièrement annulé</strong> "
                         . "(arrivée trop tardive).</small>";
            } elseif($heures_annulees > 0) {
                $message .= "<br><small class='text-warning'>"
                         . "<i class='fas fa-info-circle'></i> "
                         . number_format($heures_payees, 1, ',', ' ') . "h payée(s) sur ce cours."
                         . "</small>";
            }

        } elseif(empty($existant['heure_depart'])) {
            // DÉPART
            $heure_arrivee = $date_jour . ' ' . $existant['heure_arrivee'];
            $duree = calculerDureePresence($heure_arrivee, $datetime_actuel);

            $stmt = $pdo->prepare("
                UPDATE presences
                SET heure_depart = ?, duree = ?
                WHERE id_presence = ?
            ");
            $stmt->execute([$heure_actuelle, $duree, $existant['id_presence']]);

            $message = "🔴 <strong>$nom_complet</strong> — Départ à " . date('H:i')
                     . " (Durée sur site: " . number_format($duree, 1, ',', ' ') . "h)"
                     . "<br><small>Cours : <strong>" . htmlspecialchars($meilleur_cours['matiere_libelle'])
                     . "</strong> (" . htmlspecialchars($meilleur_cours['classe_libelle']) . ")</small>";

            if(!empty($existant['heures_annulees']) && $existant['heures_annulees'] > 0) {
                $message .= "<br><small class='text-danger'><i class='fas fa-info-circle'></i> "
                         . "Rappel : " . number_format($existant['heures_annulees'], 1, ',', ' ')
                         . "h annulée(s) sur ce cours.</small>";
            }

        } else {
            // Déjà complété
            $heure_arrivee = date('H:i', strtotime($existant['heure_arrivee']));
            $heure_depart  = date('H:i', strtotime($existant['heure_depart']));
            $duree = $existant['duree'] ?? 0;

            $erreur = "⚠️ <strong>$nom_complet</strong> a déjà complété ce cours :<br>"
                    . "<strong>" . htmlspecialchars($meilleur_cours['matiere_libelle'])
                    . "</strong> (" . htmlspecialchars($meilleur_cours['classe_libelle']) . ")<br>"
                    . "Arrivée: $heure_arrivee | Départ: $heure_depart | Durée: "
                    . number_format($duree, 1, ',', ' ') . "h";

            if(!empty($existant['heures_annulees']) && $existant['heures_annulees'] > 0) {
                $erreur .= "<br><small class='text-danger'>"
                         . number_format($existant['heures_annulees'], 1, ',', ' ')
                         . "h annulée(s) sur ce cours (arrivée tardive).</small>";
            }

            $prochain = null;
            foreach($cours_du_jour as $c) {
                if(strtotime($c['heure_debut']) > $heure_actuelle_ts) {
                    $prochain = $c;
                    break;
                }
            }
            if($prochain) {
                $erreur .= "<br><small class='text-muted'>Prochain cours : "
                         . htmlspecialchars($prochain['matiere_libelle'])
                         . " (" . htmlspecialchars($prochain['classe_libelle']) . ") à "
                         . substr($prochain['heure_debut'], 0, 5) . "</small>";
            }
        }

        return;
    }

    // ============================================================
    // NON-PRESTATAIRE
    // ============================================================
    $horaire     = getHoraireTravail($pdo, $type_employe, $employe);
    $params_paie = getParametresPaie($pdo, $type_employe, $employe);

    $heure_limite   = $horaire['heure_arrivee'];
    $retard_minutes = calculerRetardDynamique($heure_actuelle, $heure_limite);
    $statut         = determinerStatutDynamique($heure_actuelle, $heure_limite);

    $stmt = $pdo->prepare("
        SELECT * FROM presences
        WHERE id_utilisateur = ? AND type_employe = ? AND date_jour = ?
          AND id_cours IS NULL
    ");
    $stmt->execute([$id_utilisateur, $type_employe, $date_jour]);
    $existant = $stmt->fetch();

    if(!$existant) {
        // 1er scan = ARRIVÉE
        $retenue = calculerRetenueClassique($retard_minutes, $params_paie);

        $stmt = $pdo->prepare("
            INSERT INTO presences (
                id_utilisateur, type_employe, date_jour, date_presence,
                heure_arrivee, minutes_retard, statut, saisi_par,
                mois, annee, salaire_base, penalite_minute,
                seuil_tolerance, retenue
            ) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
        ");
        $stmt->execute([
            $id_utilisateur, $type_employe, $date_jour, $datetime_actuel,
            $heure_actuelle, $retard_minutes, $statut, $superviseur_id,
            date('m'), date('Y'),
            $params_paie['salaire_fixe'] ?? 0,
            $params_paie['penalite_retard_minute'] ?? 0,
            $params_paie['seuil_retard_annulation'] ?? 10,
            $retenue
        ]);

        $message = "🟢 <strong>$nom_complet</strong> — Arrivée enregistrée à " . date('H:i')
                 . "<br><small>Horaire attendu : " . substr($heure_limite, 0, 5) . "</small>";

        if($retard_minutes > 0) {
            $message .= " <span style='color:#F6AD55;'>(Retard: $retard_minutes min)</span>";
            if($retenue > 0) {
                $message .= "<br><small class='text-danger'>Retenue estimée : "
                         . number_format($retenue, 0, ',', ' ') . " FCFA</small>";
            }
        }

    } elseif(empty($existant['heure_depart'])) {
        // 2e scan = DÉPART
        $heure_arrivee = $date_jour . ' ' . $existant['heure_arrivee'];
        $duree = calculerDureePresence($heure_arrivee, $datetime_actuel);

        $stmt = $pdo->prepare("
            UPDATE presences
            SET heure_depart = ?, duree = ?
            WHERE id_presence = ?
        ");
        $stmt->execute([$heure_actuelle, $duree, $existant['id_presence']]);

        $message = "🔴 <strong>$nom_complet</strong> — Départ enregistré à " . date('H:i')
                 . " (Durée: " . number_format($duree, 1, ',', ' ') . "h)";

    } else {
        $heure_arrivee = date('H:i', strtotime($existant['heure_arrivee']));
        $heure_depart  = date('H:i', strtotime($existant['heure_depart']));
        $duree = $existant['duree'] ?? 0;
        $erreur = "⚠️ <strong>$nom_complet</strong> a déjà complété sa journée :<br>
                  Arrivée: $heure_arrivee | Départ: $heure_depart | Durée: "
                  . number_format($duree, 1, ',', ' ') . "h";
    }
}

// ============================================================
// ===== TRAITEMENT DU SCAN QR =====
// ============================================================
$message = '';
$erreur = '';

if(isset($_GET['data'])) {
    $raw_data = trim(urldecode($_GET['data']));
    error_log("[POINTAGE QR] Donnée brute reçue : " . $raw_data);

    $type = null;
    $id   = null;
    $recherche = $raw_data;

    // 1. Essayer JSON
    $decoded = json_decode(stripslashes($raw_data), true);

    if(json_last_error() === JSON_ERROR_NONE && is_array($decoded)) {
        if(isset($decoded['type'], $decoded['id'])) {
            $type = $decoded['type'];
            $id   = (int)$decoded['id'];
        }
        elseif(isset($decoded['matricule'])) {
            $recherche = $decoded['matricule'];
        }
        elseif(isset($decoded['code'])) {
            $recherche = $decoded['code'];
        }
        elseif(isset($decoded['id'])) {
            $recherche = $decoded['id'];
        }
    }

    // 2. Si pas de type/id, chercher par matricule ou ID
    if(!$type || !$id) {
        $trouve = rechercherEmploye($pdo, $recherche);
        if($trouve) {
            $type = $trouve['type'];
            $id   = ($type === 'enseignant')
                  ? (int)$trouve['data']['id_enseignant']
                  : (int)$trouve['data']['id_personnel'];
        }
    }

    // 3. Traitement
    if($type && $id) {
        traiterPointage($pdo, $type, $id, $_SESSION['user_id'], $message, $erreur);
    } else {
        $erreur = "❌ Code scanné inconnu : <strong>" . htmlspecialchars($raw_data) . "</strong>.<br>"
                . "<small>Aucun employé actif trouvé avec ce matricule ou cet identifiant. "
                . "Vérifiez que le badge correspond bien à un employé enregistré.</small>";
    }
}

// ============================================================
// ===== TRAITEMENT SAISIE MANUELLE (matricule + mot de passe) =====
// ============================================================
if(isset($_POST['matricule_manuel'], $_POST['password_manuel'])) {
    $matricule_saisi = trim($_POST['matricule_manuel']);
    $password_saisi  = $_POST['password_manuel'];

    error_log("[POINTAGE MANUEL] Tentative matricule : " . $matricule_saisi);

    if($matricule_saisi === '' || $password_saisi === '') {
        $erreur = "❌ Veuillez remplir le matricule et le mot de passe.";
    } else {
        $trouve = rechercherEmploye($pdo, $matricule_saisi);

        if(!$trouve) {
            $erreur = "❌ Matricule introuvable ou employé inactif : <strong>"
                    . htmlspecialchars($matricule_saisi) . "</strong>";
        } else {
            $employe = $trouve['data'];
            $type_emp = $trouve['type'];

            $hash_stocke = $employe['mot_de_passe']
                        ?? $employe['password']
                        ?? $employe['mdp']
                        ?? null;

            if(!$hash_stocke) {
                $erreur = "❌ Aucun mot de passe défini pour cet employé. "
                        . "Contactez l'administrateur.";
            } elseif(!verifierMotDePasse($password_saisi, $hash_stocke)) {
                $erreur = "❌ Mot de passe incorrect pour le matricule <strong>"
                        . htmlspecialchars($matricule_saisi) . "</strong>.";
            } else {
                $id_emp = ($type_emp === 'enseignant')
                        ? (int)$employe['id_enseignant']
                        : (int)$employe['id_personnel'];

                traiterPointage($pdo, $type_emp, $id_emp, $_SESSION['user_id'], $message, $erreur);
            }
        }
    }
}

// ===== STATS DU JOUR =====
$stmt = $pdo->prepare("
    SELECT 
        COUNT(*) as total,
        SUM(CASE WHEN statut = 'PRESENT' THEN 1 ELSE 0 END) as presents,
        SUM(CASE WHEN statut = 'RETARD'  THEN 1 ELSE 0 END) as retards,
        SUM(CASE WHEN heure_depart IS NOT NULL THEN 1 ELSE 0 END) as partis
    FROM presences 
    WHERE date_jour = CURDATE()
");
$stmt->execute();
$stats_jour = $stmt->fetch();

// ===== LIEN TABLEAU DE BORD SELON LE RÔLE =====
function lienTableauDeBord($role_nom) {
    switch ($role_nom) {
        case 'PROMOTEUR':               return 'admin.php';
        case 'DG':                      return 'admin_dg.php';
        case 'DGA':                     return 'admin_dg.php';
        case 'DAF':                     return 'admin_daf.php';
        case 'RESPONSABLE_PEDAGOGIQUE': return 'admin_responsable_dashboard.php';
        case 'DIRECTEUR_ETUDES':        return 'admin_directeur_etudes.php';
        case 'SURVEILLANT_GENERAL':     return 'admin_surveillant.php';
        case 'COMPTABLE':               return 'admin_comptable.php';
        case 'GESTIONNAIRE':
        case 'CAISSE':                  return 'gestionnaire_dashboard.php';
        case 'SUPERVISEUR':             return 'admin_superviseur.php';
        default:                        return 'admin_superviseur.php';
    }
}
$lien_dashboard = lienTableauDeBord($role_nom);
?>
<!DOCTYPE html>
<html lang="fr">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Scanner QR Code - Centre Scolaire Henri Asnath</title>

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
                <p class="text-uppercase fw-bold mb-2 px-2 mt-2"
                   style="color: rgba(212, 175, 55, 0.7); font-size: 0.65rem; letter-spacing: 0.15em;">
                    Menu principal
                </p>
                <!-- ✅ TABLEAU DE BORD DE LA PERSONNE CONNECTÉE -->
                <a href="<?= htmlspecialchars($lien_dashboard) ?>"
                   class="d-flex align-items-center gap-2 px-3 py-2 rounded-3 mb-1 text-decoration-none fw-medium"
                   style="color: rgba(255,255,255,0.65); font-size: 0.875rem;">
                    <i class="fas fa-home" style="width: 20px; text-align: center;"></i> Tableau de bord
                </a>
                <a href="admin_presences.php"
                   class="d-flex align-items-center gap-2 px-3 py-2 rounded-3 mb-1 text-decoration-none fw-medium"
                   style="background: rgba(212, 175, 55, 0.15); color: #D4AF37; border-left: 3px solid #D4AF37; font-size: 0.875rem;">
                    <i class="fas fa-qrcode" style="width: 20px; text-align: center;"></i> Scanner QR Code
                </a>
                <a href="admin_employes.php"
                   class="d-flex align-items-center gap-2 px-3 py-2 rounded-3 mb-1 text-decoration-none fw-medium"
                   style="color: rgba(255,255,255,0.65); font-size: 0.875rem;">
                    <i class="fas fa-users" style="width: 20px; text-align: center;"></i> Employés
                </a>
                <a href="admin_badges.php"
                   class="d-flex align-items-center gap-2 px-3 py-2 rounded-3 mb-1 text-decoration-none fw-medium"
                   style="color: rgba(255,255,255,0.65); font-size: 0.875rem;">
                    <i class="fas fa-id-card" style="width: 20px; text-align: center;"></i> Badges
                </a>
                <a href="logout.php"
                   class="d-flex align-items-center gap-2 px-3 py-2 rounded-3 mt-4 text-decoration-none fw-medium"
                   style="color: #FCA5A5; font-size: 0.875rem;">
                    <i class="fas fa-sign-out-alt" style="width: 20px; text-align: center;"></i> Déconnexion
                </a>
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
                    <?= htmlspecialchars($sidebar_initiales ?: 'U') ?>
                </div>
                <div class="flex-grow-1 min-w-0">
                    <p class="mb-0 fw-semibold text-white text-truncate" style="font-size: 0.85rem;">
                        <?= htmlspecialchars($sidebar_fullname ?: 'Utilisateur') ?>
                    </p>
                    <span class="badge rounded-pill fw-bold text-uppercase"
                          style="background: rgba(212, 175, 55, 0.2); color: #E8C860; font-size: 0.55rem;">
                        <?= htmlspecialchars($role_libelle ?: 'Utilisateur') ?>
                    </span>
                </div>
            </div>
        </div>

        <nav class="flex-grow-1 p-3 overflow-auto">
            <p class="text-uppercase fw-bold mb-2 px-2 mt-2"
               style="color: rgba(212, 175, 55, 0.7); font-size: 0.65rem; letter-spacing: 0.15em;">
                Menu principal
            </p>
            <!-- ✅ TABLEAU DE BORD DE LA PERSONNE CONNECTÉE -->
            <a href="<?= htmlspecialchars($lien_dashboard) ?>"
               class="d-flex align-items-center gap-2 px-3 py-2 rounded-3 mb-1 text-decoration-none fw-medium"
               style="color: rgba(255,255,255,0.65); font-size: 0.875rem;">
                <i class="fas fa-home" style="width: 20px; text-align: center;"></i> Tableau de bord
            </a>
            <a href="admin_presences.php"
               class="d-flex align-items-center gap-2 px-3 py-2 rounded-3 mb-1 text-decoration-none fw-medium"
               style="background: rgba(212, 175, 55, 0.15); color: #D4AF37; border-left: 3px solid #D4AF37; font-size: 0.875rem;">
                <i class="fas fa-qrcode" style="width: 20px; text-align: center;"></i> Scanner QR Code
            </a>
            <a href="admin_employes.php"
               class="d-flex align-items-center gap-2 px-3 py-2 rounded-3 mb-1 text-decoration-none fw-medium"
               style="color: rgba(255,255,255,0.65); font-size: 0.875rem;">
                <i class="fas fa-users" style="width: 20px; text-align: center;"></i> Employés
            </a>
            <a href="admin_badges.php"
               class="d-flex align-items-center gap-2 px-3 py-2 rounded-3 mb-1 text-decoration-none fw-medium"
               style="color: rgba(255,255,255,0.65); font-size: 0.875rem;">
                <i class="fas fa-id-card" style="width: 20px; text-align: center;"></i> Badges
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

    <!-- ===== CONTENU PRINCIPAL ===== -->
    <main class="flex-grow-1" style="min-width: 0;">
        <style>@media(min-width: 992px){main{ margin-left: 260px !important; }}</style>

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
                            <i class="fas fa-qrcode me-2" style="color: #D4AF37;"></i>
                            Scanner QR Code
                        </h4>
                        <p class="text-secondary small mb-0">
                            Scannez le badge : arrivée au 1<sup>er</sup> scan, départ au 2<sup>e</sup> scan du jour
                        </p>
                    </div>
                </div>
                <div class="d-flex align-items-center gap-2 flex-wrap">
                    <span class="badge rounded-pill fw-semibold"
                          style="background: rgba(10, 37, 64, 0.08); color: #0A2540; font-size: 0.78rem; padding: 8px 16px;">
                        <i class="far fa-calendar-alt me-1" style="color: #D4AF37;"></i><?= date('d/m/Y') ?>
                    </span>
                </div>
            </div>

            <!-- STATS -->
            <div class="row g-3 mb-4">
                <div class="col-6 col-md-3">
                    <div class="card border-0 rounded-4 shadow-sm p-3 h-100 text-center">
                        <div class="fw-black mb-1" style="font-size: 1.85rem; color: #0A2540; letter-spacing: -0.5px;">
                            <?= (int)($stats_jour['total'] ?? 0) ?>
                        </div>
                        <div class="small text-secondary fw-semibold text-uppercase" style="font-size: 0.7rem; letter-spacing: 0.08em;">
                            Total scans
                        </div>
                    </div>
                </div>
                <div class="col-6 col-md-3">
                    <div class="card border-0 rounded-4 shadow-sm p-3 h-100 text-center">
                        <div class="fw-black mb-1" style="font-size: 1.85rem; color: #059669; letter-spacing: -0.5px;">
                            <?= (int)($stats_jour['presents'] ?? 0) ?>
                        </div>
                        <div class="small text-secondary fw-semibold text-uppercase" style="font-size: 0.7rem; letter-spacing: 0.08em;">
                            Présents
                        </div>
                    </div>
                </div>
                <div class="col-6 col-md-3">
                    <div class="card border-0 rounded-4 shadow-sm p-3 h-100 text-center">
                        <div class="fw-black mb-1" style="font-size: 1.85rem; color: #D97706; letter-spacing: -0.5px;">
                            <?= (int)($stats_jour['retards'] ?? 0) ?>
                        </div>
                        <div class="small text-secondary fw-semibold text-uppercase" style="font-size: 0.7rem; letter-spacing: 0.08em;">
                            Retards
                        </div>
                    </div>
                </div>
                <div class="col-6 col-md-3">
                    <div class="card border-0 rounded-4 shadow-sm p-3 h-100 text-center">
                        <div class="fw-black mb-1" style="font-size: 1.85rem; color: #2563EB; letter-spacing: -0.5px;">
                            <?= (int)($stats_jour['partis'] ?? 0) ?>
                        </div>
                        <div class="small text-secondary fw-semibold text-uppercase" style="font-size: 0.7rem; letter-spacing: 0.08em;">
                            Sont partis
                        </div>
                    </div>
                </div>
            </div>

            <!-- ZONE SCAN -->
            <div class="row justify-content-center">
                <div class="col-lg-8">
                    <div class="card border-0 rounded-4 shadow-sm">
                        <div class="card-body p-4 text-center">

                            <div class="mb-3">
                                <div class="d-inline-flex align-items-center justify-content-center rounded-circle"
                                     style="width: 100px; height: 100px; background: rgba(10, 37, 64, 0.08);">
                                    <i class="fas fa-qrcode" style="font-size: 3rem; color: #0A2540;"></i>
                                </div>
                            </div>

                            <h5 class="fw-bold mb-2" style="color: #0A2540;">Scanner un badge</h5>
                            <p class="text-secondary small mb-4">
                                Utilisez la caméra pour scanner le QR Code du badge de l'employé
                            </p>

                            <div id="qrReader" class="mx-auto mb-3"
                                 style="width: 100%; max-width: 420px; border-radius: 12px; overflow: hidden;"></div>

                            <p class="text-secondary small mb-4">
                                <i class="fas fa-info-circle me-1" style="color: #D4AF37;"></i>
                                Si la caméra ne démarre pas, utilisez la saisie manuelle ci-dessous.
                            </p>

                            <!-- SAISIE MANUELLE -->
                            <div class="text-start p-3 rounded-3 mb-4"
                                 style="background: #F8FAFC; border: 1px solid #E2E8F0;">
                                <label class="form-label fw-semibold small text-uppercase mb-3"
                                       style="color: #0A2540; font-size: 0.72rem; letter-spacing: 0.04em;">
                                    <i class="fas fa-keyboard me-1" style="color: #D4AF37;"></i>
                                    Saisie manuelle (si caméra indisponible)
                                </label>

                                <div class="mb-2">
                                    <input type="text" id="matriculeInput"
                                           class="form-control rounded-3"
                                           placeholder="Matricule de l'employé"
                                           autocomplete="off"
                                           style="border: 2px solid #E2E8F0; padding: 10px 14px; font-size: 0.9rem;">
                                </div>

                                <div class="mb-3">
                                    <input type="password" id="passwordInput"
                                           class="form-control rounded-3"
                                           placeholder="Mot de passe"
                                           autocomplete="off"
                                           style="border: 2px solid #E2E8F0; padding: 10px 14px; font-size: 0.9rem;">
                                </div>

                                <button class="btn rounded-3 fw-semibold text-white w-100 py-2"
                                        style="background: #0A2540; border: none;"
                                        onclick="validerSaisieManuelle()">
                                    <i class="fas fa-sign-in-alt me-1" style="color: #D4AF37;"></i>
                                    Valider le pointage
                                </button>

                                <small class="text-secondary d-block mt-2">
                                    L'employé saisit son matricule et son mot de passe pour valider son pointage.
                                </small>
                            </div>

                            <!-- RÉSULTAT -->
                            <?php if($message): ?>
                                <div class="text-start p-3 rounded-3 mb-3"
                                     style="background: #DCFCE7; border-left: 4px solid #10B981; color: #166534;">
                                    <div class="d-flex align-items-start gap-2">
                                        <i class="fas fa-check-circle mt-1" style="font-size: 1.25rem;"></i>
                                        <div class="flex-grow-1 small"><?= $message ?></div>
                                    </div>
                                </div>
                            <?php endif; ?>

                            <?php if($erreur): ?>
                                <div class="text-start p-3 rounded-3 mb-3"
                                     style="background: #FEE2E2; border-left: 4px solid #DC2626; color: #991B1B;">
                                    <div class="d-flex align-items-start gap-2">
                                        <i class="fas fa-exclamation-circle mt-1" style="font-size: 1.25rem;"></i>
                                        <div class="flex-grow-1 small"><?= $erreur ?></div>
                                    </div>
                                </div>
                            <?php endif; ?>

                            <div class="mt-4 pt-3 border-top">
                                <p class="text-secondary small mb-2">Pas encore de badge pour cet employé ?</p>
                                <a href="admin_badges.php"
                                   class="btn btn-sm rounded-pill fw-semibold px-4"
                                   style="background: rgba(10, 37, 64, 0.08); color: #0A2540; border: 1px solid rgba(10, 37, 64, 0.15);">
                                    <i class="fas fa-id-card me-1" style="color: #D4AF37;"></i> Créer / imprimer les badges
                                </a>
                            </div>

                        </div>
                    </div>
                </div>
            </div>

            <div class="text-center text-secondary py-4 mt-4 border-top">
                <small>&copy; <?= date('Y') ?> Centre Scolaire Henri Asnath — Tous droits réservés</small>
            </div>
        </div>
    </main>
</div>

<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/js/bootstrap.bundle.min.js"></script>
<script src="https://cdnjs.cloudflare.com/ajax/libs/html5-qrcode/2.3.8/html5-qrcode.min.js"></script>

<script>
// ===== SAISIE MANUELLE (matricule + mot de passe) =====
function validerSaisieManuelle() {
    const matricule = document.getElementById('matriculeInput').value.trim();
    const password  = document.getElementById('passwordInput').value;

    if (!matricule || !password) {
        alert('Veuillez remplir le matricule et le mot de passe.');
        return;
    }

    const form = document.createElement('form');
    form.method = 'POST';
    form.action = 'admin_presences.php';

    const inputM = document.createElement('input');
    inputM.type = 'hidden';
    inputM.name = 'matricule_manuel';
    inputM.value = matricule;

    const inputP = document.createElement('input');
    inputP.type = 'hidden';
    inputP.name = 'password_manuel';
    inputP.value = password;

    form.appendChild(inputM);
    form.appendChild(inputP);
    document.body.appendChild(form);
    form.submit();
}

// Support Enter dans les champs
document.addEventListener('DOMContentLoaded', function() {
    const mat = document.getElementById('matriculeInput');
    const pwd = document.getElementById('passwordInput');
    if(mat) mat.addEventListener('keypress', e => { if(e.key === 'Enter') validerSaisieManuelle(); });
    if(pwd) pwd.addEventListener('keypress', e => { if(e.key === 'Enter') validerSaisieManuelle(); });
});

// ===== SCAN CAMÉRA =====
let dejaTraite = false;
let qrRegion = null;

function onScanSuccess(decodedText) {
    if (dejaTraite) return;
    dejaTraite = true;

    try {
        const url = new URL(decodedText, window.location.href);
        const data = url.searchParams.get('data');
        if (data) {
            window.location.href = 'admin_presences.php?data=' + data;
            return;
        }
    } catch (e) {}

    window.location.href = 'admin_presences.php?data=' + encodeURIComponent(decodedText);
}

document.addEventListener('DOMContentLoaded', function() {
    if (typeof Html5Qrcode !== 'undefined') {
        qrRegion = new Html5Qrcode('qrReader');
        Html5Qrcode.getCameras().then(cameras => {
            if (cameras && cameras.length) {
                const cameraId = cameras.find(c => c.label.toLowerCase().includes('back'))?.id
                              || cameras[cameras.length - 1].id;
                qrRegion.start(
                    cameraId,
                    { fps: 10, qrbox: 250 },
                    onScanSuccess
                ).catch(err => {
                    console.warn('Erreur caméra:', err);
                });
            }
        }).catch(err => {
            console.warn('Pas de caméra détectée:', err);
        });
    }
});

window.addEventListener('beforeunload', function() {
    if (qrRegion) {
        try { qrRegion.stop(); } catch (e) {}
    }
});
</script>

</body>
</html>