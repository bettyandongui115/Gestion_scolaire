<?php
// calcul_paie.php - Moteur de calcul des salaires et heures
// VERSION BATCH OPTIMISÉE - Préchargement en masse pour éviter les timeouts MySQL

// ============================================================
// CACHE INTERNE
// ============================================================
$GLOBALS['__PAIE_CACHE'] = [];

function prechargerDonneesPaie($pdo, $type_employe, $mois, $annee) {
    $cache_key = $type_employe . '-' . $annee . '-' . $mois;
    if (isset($GLOBALS['__PAIE_CACHE'][$cache_key])) {
        return;
    }

    $date_debut = sprintf('%04d-%02d-01', $annee, $mois);
    $date_fin = date('Y-m-t', strtotime($date_debut));

    $data = [
        'presences_groupees'  => [],
        'cours_prestataires'  => [],
        'employes'            => [],
    ];

    // 1. Employés
    if ($type_employe === 'enseignant') {
        $stmt = $pdo->prepare("SELECT * FROM enseignants WHERE actif = 1");
    } else {
        $stmt = $pdo->prepare("SELECT * FROM personnel_administratif WHERE actif = 1");
    }
    $stmt->execute();
    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $emp) {
        $id = (int)($emp['id_enseignant'] ?? $emp['id_personnel'] ?? 0);
        if ($id > 0) $data['employes'][$id] = $emp;
    }

    // 2. Présences groupées par employé et par jour
    $stmt = $pdo->prepare("
        SELECT 
            id_utilisateur,
            date_jour,
            MIN(date_presence) AS arrivee,
            MAX(date_presence) AS depart,
            COUNT(*) AS nb_scans,
            MIN(heure_arrivee) AS heure_arrivee_min,
            MAX(heure_depart)  AS heure_depart_max,
            SUM(minutes_retard) AS total_retard,
            SUM(duree) AS total_duree
        FROM presences
        WHERE type_employe = :type_employe
          AND date_jour BETWEEN :date_debut AND :date_fin
        GROUP BY id_utilisateur, date_jour
        ORDER BY id_utilisateur, date_jour
    ");
    $stmt->execute([
        'type_employe' => $type_employe,
        'date_debut'   => $date_debut,
        'date_fin'     => $date_fin
    ]);
    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
        $id_u = (int)$row['id_utilisateur'];
        $jour = $row['date_jour'];
        if (!isset($data['presences_groupees'][$id_u])) {
            $data['presences_groupees'][$id_u] = [];
        }
        $data['presences_groupees'][$id_u][$jour] = [
            'arrivee'         => $row['arrivee'],
            'depart'          => $row['depart'],
            'nb_scans'        => (int)$row['nb_scans'],
            'heure_arrivee'   => $row['heure_arrivee_min'],
            'heure_depart'    => $row['heure_depart_max'],
            'total_retard'    => (int)($row['total_retard'] ?? 0),
            'total_duree'     => (float)($row['total_duree'] ?? 0),
        ];
    }

    // 3. Prestataires : cours scannés avec tarif horaire via parametres_paie
    if ($type_employe === 'enseignant') {
        $stmt = $pdo->prepare("
            SELECT 
                p.id_utilisateur,
                p.date_jour,
                p.date_presence AS heure_scan,
                cr.heure_debut AS heure_debut_prevue,
                cr.heure_fin AS heure_fin_prevue,
                cr.ordre,
                c.id_enseignant,
                c.id_matiere,
                cl.id_niveau,
                COALESCE(pp.taux_horaire, 0) AS taux_horaire,
                COALESCE(pp.seuil_retard_annulation, 10) AS seuil_retard_annulation
            FROM presences p
            JOIN emplois_temps_cours c        ON c.id_enseignant = p.id_utilisateur
            JOIN emplois_temps_creneaux cr    ON cr.id_creneau = c.id_creneau
            JOIN emplois_temps_jours j        ON j.id_jour = cr.id_jour
            JOIN emplois_temps et             ON et.id_emploi = j.id_emploi
            JOIN classes cl                   ON cl.id_classe = et.id_classe
            LEFT JOIN parametres_paie pp      ON pp.id_niveau = cl.id_niveau 
                                              AND pp.type_employe = 'prestataire'
            WHERE p.type_employe = 'enseignant'
              AND p.date_jour BETWEEN :date_debut AND :date_fin
              AND cr.id_jour = WEEKDAY(p.date_jour) + 1
              AND et.statut IN ('VALIDE_DIRECTEUR','ENVOYE_ENSEIGNANTS')
              AND et.est_actif = 1
        ");
        $stmt->execute([
            'date_debut' => $date_debut,
            'date_fin'   => $date_fin
        ]);
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $id_u = (int)$row['id_utilisateur'];
            if (!isset($data['cours_prestataires'][$id_u])) {
                $data['cours_prestataires'][$id_u] = [];
            }
            $data['cours_prestataires'][$id_u][] = $row;
        }
    }

    $GLOBALS['__PAIE_CACHE'][$cache_key] = $data;
}

function viderCachePaie() {
    $GLOBALS['__PAIE_CACHE'] = [];
}

// ============================================================
// POINT D'ENTRÉE
// ============================================================
function calculerPaieEmploye($id_utilisateur, $type_employe, $mois, $annee, $pdo) {
    prechargerDonneesPaie($pdo, $type_employe, $mois, $annee);

    if ($type_employe === 'enseignant') {
        return calculerPaieEnseignant((int)$id_utilisateur, (int)$mois, (int)$annee, $pdo);
    }
    if ($type_employe === 'personnel') {
        return calculerPaiePersonnel((int)$id_utilisateur, (int)$mois, (int)$annee, $pdo);
    }
    return null;
}

function calculerPaieEnseignant($id_enseignant, $mois, $annee, $pdo) {
    $cache_key = 'enseignant-' . $annee . '-' . $mois;

    if (isset($GLOBALS['__PAIE_CACHE'][$cache_key]['employes'][$id_enseignant])) {
        $enseignant = $GLOBALS['__PAIE_CACHE'][$cache_key]['employes'][$id_enseignant];
    } else {
        $stmt = $pdo->prepare("SELECT * FROM enseignants WHERE id_enseignant = ?");
        $stmt->execute([$id_enseignant]);
        $enseignant = $stmt->fetch(PDO::FETCH_ASSOC);
    }

    if (!$enseignant) return null;

    // ===== PRESTATAIRE =====
    if ($enseignant['statut_emploi'] === 'PRESTATAIRE') {
        $cours_scannes = $GLOBALS['__PAIE_CACHE'][$cache_key]['cours_prestataires'][$id_enseignant] ?? [];

        if (empty($cours_scannes)) {
            $date_debut = sprintf('%04d-%02d-01', $annee, $mois);
            $date_fin = date('Y-m-t', strtotime($date_debut));

            $stmt = $pdo->prepare("
                SELECT 
                    p.date_jour,
                    p.date_presence AS heure_scan,
                    cr.heure_debut AS heure_debut_prevue,
                    cr.heure_fin AS heure_fin_prevue,
                    cr.ordre,
                    c.id_matiere,
                    cl.id_niveau,
                    COALESCE(pp.taux_horaire, 0) AS taux_horaire,
                    COALESCE(pp.seuil_retard_annulation, 10) AS seuil_retard_annulation
                FROM presences p
                JOIN emplois_temps_cours c        ON c.id_enseignant = p.id_utilisateur
                JOIN emplois_temps_creneaux cr    ON cr.id_creneau = c.id_creneau
                JOIN emplois_temps_jours j        ON j.id_jour = cr.id_jour
                JOIN emplois_temps et             ON et.id_emploi = j.id_emploi
                JOIN classes cl                   ON cl.id_classe = et.id_classe
                LEFT JOIN parametres_paie pp      ON pp.id_niveau = cl.id_niveau 
                                                  AND pp.type_employe = 'prestataire'
                WHERE p.id_utilisateur = :id_enseignant
                  AND p.type_employe = 'enseignant'
                  AND p.date_jour BETWEEN :date_debut AND :date_fin
                  AND cr.id_jour = WEEKDAY(p.date_jour) + 1
                  AND et.statut IN ('VALIDE_DIRECTEUR','ENVOYE_ENSEIGNANTS')
                  AND et.est_actif = 1
            ");
            $stmt->execute([
                'id_enseignant' => $id_enseignant,
                'date_debut'    => $date_debut,
                'date_fin'      => $date_fin
            ]);
            $cours_scannes = $stmt->fetchAll(PDO::FETCH_ASSOC);
        }

        $heures_validees = 0;
        $heures_annulees = 0;
        $salaire_brut = 0;

        foreach ($cours_scannes as $cours) {
            $scan = new DateTime($cours['heure_scan']);
            $debut = new DateTime($cours['date_jour'] . ' ' . $cours['heure_debut_prevue']);
            $retard_minutes = ($scan->getTimestamp() - $debut->getTimestamp()) / 60;
            $duree_cours = (strtotime($cours['heure_fin_prevue']) - strtotime($cours['heure_debut_prevue'])) / 3600;

            $seuil = (int)($cours['seuil_retard_annulation'] ?? 10);
            $taux  = (float)($cours['taux_horaire'] ?? 0);

            if ($retard_minutes <= $seuil) {
                $heures_validees += $duree_cours;
                $salaire_brut += ($duree_cours * $taux);
            } else {
                $heures_payees = max(0, $duree_cours - 1);
                $heures_validees += $heures_payees;
                $heures_annulees += 1;
                $salaire_brut += ($heures_payees * $taux);
            }
        }

        $taux_horaire_moyen = $heures_validees > 0 ? $salaire_brut / $heures_validees : 0;

        return [
            'type_contrat'        => 'PRESTATAIRE',
            'heures_validees'     => $heures_validees,
            'heures_annulees'     => $heures_annulees,
            'taux_horaire_moyen'  => $taux_horaire_moyen,
            'salaire_base'        => 0,
            'penalites'           => 0,
            'salaire_brut'        => $salaire_brut,
            'salaire_net'         => $salaire_brut
        ];
    }

    // ===== PERMANENT =====
    return calculerPaieFixe(
        (float)($enseignant['salaire_base'] ?? 0),
        (float)($enseignant['penalite_retard_minute'] ?? 0),
        (string)($enseignant['heure_debut_officielle'] ?? '07:30:00'),
        $id_enseignant,
        'enseignant',
        $mois,
        $annee,
        $pdo
    );
}

function calculerPaiePersonnel($id_personnel, $mois, $annee, $pdo) {
    $cache_key = 'personnel-' . $annee . '-' . $mois;

    if (isset($GLOBALS['__PAIE_CACHE'][$cache_key]['employes'][$id_personnel])) {
        $personnel = $GLOBALS['__PAIE_CACHE'][$cache_key]['employes'][$id_personnel];
    } else {
        $stmt = $pdo->prepare("SELECT * FROM personnel_administratif WHERE id_personnel = ?");
        $stmt->execute([$id_personnel]);
        $personnel = $stmt->fetch(PDO::FETCH_ASSOC);
    }

    if (!$personnel) return null;

    return calculerPaieFixe(
        (float)($personnel['salaire_base'] ?? 0),
        (float)($personnel['penalite_retard_minute'] ?? 0),
        (string)($personnel['heure_debut_officielle'] ?? '07:30:00'),
        $id_personnel,
        'personnel',
        $mois,
        $annee,
        $pdo
    );
}

function calculerPaieFixe($salaire_base, $taux_penalite_minute, $heure_debut_officielle, $id_utilisateur, $type_employe, $mois, $annee, $pdo) {
    $cache_key = $type_employe . '-' . $annee . '-' . $mois;

    if (isset($GLOBALS['__PAIE_CACHE'][$cache_key]['presences_groupees'][$id_utilisateur])) {
        $presences_par_jour = $GLOBALS['__PAIE_CACHE'][$cache_key]['presences_groupees'][$id_utilisateur];
    } else {
        $date_debut = sprintf('%04d-%02d-01', $annee, $mois);
        $date_fin = date('Y-m-t', strtotime($date_debut));
        $stmt = $pdo->prepare("
            SELECT date_jour, MIN(date_presence) AS premiere_arrivee
            FROM presences
            WHERE id_utilisateur = :id_utilisateur
              AND type_employe = :type_employe
              AND date_jour BETWEEN :date_debut AND :date_fin
            GROUP BY date_jour
        ");
        $stmt->execute([
            'id_utilisateur' => $id_utilisateur,
            'type_employe'   => $type_employe,
            'date_debut'     => $date_debut,
            'date_fin'       => $date_fin
        ]);
        $presences_par_jour = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $p) {
            $presences_par_jour[$p['date_jour']] = ['arrivee' => $p['premiere_arrivee']];
        }
    }

    $total_minutes_retard = 0;
    $jours_presents = count($presences_par_jour);

    foreach ($presences_par_jour as $jour => $p) {
        $arrivee = $p['arrivee'] ?? null;
        if (!$arrivee) continue;
        $scan = new DateTime($arrivee);
        $limite = new DateTime($jour . ' ' . $heure_debut_officielle);
        if ($scan > $limite) {
            $total_minutes_retard += ($scan->getTimestamp() - $limite->getTimestamp()) / 60;
        }
    }

    $total_penalites = $total_minutes_retard * $taux_penalite_minute;
    $salaire_net = max(0, $salaire_base - $total_penalites);

    return [
        'type_contrat'    => 'PERMANENT',
        'heures_validees' => 0,
        'heures_annulees' => 0,
        'jours_presents'  => $jours_presents,
        'salaire_base'    => $salaire_base,
        'minutes_retard'  => $total_minutes_retard,
        'penalites'       => $total_penalites,
        'salaire_brut'    => $salaire_base,
        'salaire_net'     => $salaire_net
    ];
}

function getHeuresTravailleesJournalieres($pdo, $id_utilisateur, $type_employe, $mois, $annee) {
    $cache_key = $type_employe . '-' . $annee . '-' . $mois;

    if (isset($GLOBALS['__PAIE_CACHE'][$cache_key]['presences_groupees'][$id_utilisateur])) {
        $jours = $GLOBALS['__PAIE_CACHE'][$cache_key]['presences_groupees'][$id_utilisateur];
    } else {
        $date_debut = sprintf('%04d-%02d-01', $annee, $mois);
        $date_fin = date('Y-m-t', strtotime($date_debut));
        $stmt = $pdo->prepare("
            SELECT date_jour, MIN(date_presence) AS arrivee, MAX(date_presence) AS depart, COUNT(*) AS nb_scans
            FROM presences
            WHERE id_utilisateur = :id_utilisateur
              AND type_employe = :type_employe
              AND date_jour BETWEEN :date_debut AND :date_fin
            GROUP BY date_jour
        ");
        $stmt->execute([
            'id_utilisateur' => $id_utilisateur,
            'type_employe'   => $type_employe,
            'date_debut'     => $date_debut,
            'date_fin'       => $date_fin
        ]);
        $jours = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $j) {
            $jours[$j['date_jour']] = $j;
        }
    }

    $total_heures = 0;
    foreach ($jours as $j) {
        if ((int)$j['nb_scans'] >= 2 && !empty($j['arrivee']) && !empty($j['depart'])) {
            $duree = (strtotime($j['depart']) - strtotime($j['arrivee'])) / 3600;
            $total_heures += max(0, $duree);
        }
    }

    return [
        'heures_travaillees' => $total_heures,
        'jours_presents'     => count($jours),
        'detail_jours'       => $jours
    ];
}