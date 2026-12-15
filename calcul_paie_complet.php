<?php
// calcul_paie_complet.php - Moteur de calcul avancé des salaires avec fiches de paie

require_once 'database.php';

/**
 * Classe principale de gestion des paies
 */
class GestionPaie {
    private $pdo;
    private $mois;
    private $annee;
    
    public function __construct($pdo, $mois = null, $annee = null) {
        $this->pdo = $pdo;
        $this->mois = $mois ?? date('m');
        $this->annee = $annee ?? date('Y');
    }
    
    /**
     * Génère les fiches de paie pour tous les employés du mois
     */
    public function genererToutesFichesPaie() {
        $this->pdo->beginTransaction();
        
        try {
            // 1. Récupérer tous les enseignants actifs
            $enseignants = $this->getEnseignants();
            $personnel = $this->getPersonnel();
            
            $resultats = [];
            
            // Générer les fiches des enseignants
            foreach ($enseignants as $enseignant) {
                $resultats[] = $this->genererFicheEnseignantPublic($enseignant);
            }
            
            // Générer les fiches du personnel
            foreach ($personnel as $p) {
                $resultats[] = $this->genererFichePersonnelPublic($p);
            }
            
            $this->pdo->commit();
            return $resultats;
            
        } catch (Exception $e) {
            $this->pdo->rollBack();
            throw $e;
        }
    }
    
    /**
     * Récupère tous les enseignants actifs
     */
    private function getEnseignants() {
        $stmt = $this->pdo->prepare("
            SELECT 
                e.*, 
                n.libelle as niveau_libelle,
                pp.taux_horaire, 
                pp.salaire_fixe, 
                pp.penalite_retard_minute, 
                pp.seuil_retard_annulation
            FROM enseignants e
            LEFT JOIN niveaux n ON e.id_niveau = n.id_niveau
            LEFT JOIN parametres_paie pp ON e.id_niveau = pp.id_niveau AND pp.type_employe = 'enseignant'
            WHERE e.actif = 1
        ");
        $stmt->execute();
        return $stmt->fetchAll();
    }
    
    /**
     * Récupère tout le personnel administratif actif
     */
    private function getPersonnel() {
        $stmt = $this->pdo->prepare("
            SELECT 
                p.*, 
                pp.salaire_fixe, 
                pp.penalite_retard_minute
            FROM personnel_administratif p
            LEFT JOIN parametres_paie pp ON p.id_role = pp.id_niveau AND pp.type_employe = 'personnel'
            WHERE p.actif = 1
        ");
        $stmt->execute();
        return $stmt->fetchAll();
    }
    
    /**
     * Génère la fiche de paie d'un enseignant (PUBLIC)
     */
    public function genererFicheEnseignantPublic($enseignant) {
        return $this->genererFicheEnseignant($enseignant);
    }
    
    /**
     * Génère la fiche de paie du personnel administratif (PUBLIC)
     */
    public function genererFichePersonnelPublic($personnel) {
        return $this->genererFichePersonnel($personnel);
    }
    
    /**
     * Génère la fiche de paie d'un enseignant (PRIVÉ)
     */
    private function genererFicheEnseignant($enseignant) {
        // Pour les enseignants, l'id est id_enseignant
        $id_employe = $enseignant['id_enseignant'];
        $nom_complet = $enseignant['prenom'] . ' ' . $enseignant['nom'];
        $type_contrat = $enseignant['statut_emploi'] ?? 'PERMANENT';
        $id_niveau = $enseignant['id_niveau'] ?? null;
        
        // Récupérer les paramètres de paie
        $params = $this->getParametresPaie($id_niveau, 'enseignant');
        
        // Récupérer les présences du mois pour cet enseignant
        $presences = $this->getPresencesEmploye($id_employe, 'enseignant');
        
        // Calculer les heures et retards
        $heures = $this->calculerHeuresEnseignant($presences, $type_contrat, $params, $enseignant);
        
        // Vérifier si une fiche existe déjà
        $fiche_id = $this->getFicheExistante($id_employe, 'enseignant');
        
        if ($fiche_id) {
            // Mettre à jour la fiche existante
            return $this->updateFichePaie($fiche_id, $heures);
        } else {
            // Créer une nouvelle fiche
            return $this->createFichePaie($id_employe, 'enseignant', $heures);
        }
    }
    
    /**
     * Génère la fiche de paie du personnel administratif (PRIVÉ)
     */
    private function genererFichePersonnel($personnel) {
        // Pour le personnel, l'id est id_personnel
        $id_employe = $personnel['id_personnel'];
        $nom_complet = $personnel['prenom'] . ' ' . $personnel['nom'];
        
        // Récupérer les présences
        $presences = $this->getPresencesEmploye($id_employe, 'personnel');
        
        // Calculer les heures et retards
        $heures = $this->calculerHeuresPersonnel($presences, $personnel);
        
        $fiche_id = $this->getFicheExistante($id_employe, 'personnel');
        
        if ($fiche_id) {
            return $this->updateFichePaie($fiche_id, $heures);
        } else {
            return $this->createFichePaie($id_employe, 'personnel', $heures);
        }
    }
    
    /**
     * Récupère les paramètres de paie pour un niveau
     */
    private function getParametresPaie($id_niveau, $type) {
        if (!$id_niveau) {
            // Paramètres par défaut
            $stmt = $this->pdo->prepare("
                SELECT * FROM parametres_paie 
                WHERE id_niveau = 0 AND type_employe = ?
                LIMIT 1
            ");
            $stmt->execute([$type]);
            $params = $stmt->fetch();
            
            if (!$params) {
                return [
                    'taux_horaire' => 0,
                    'salaire_fixe' => 0,
                    'penalite_retard_minute' => 0,
                    'seuil_retard_annulation' => 10
                ];
            }
            return $params;
        }
        
        $stmt = $this->pdo->prepare("
            SELECT * FROM parametres_paie 
            WHERE id_niveau = ? AND type_employe = ?
            LIMIT 1
        ");
        $stmt->execute([$id_niveau, $type]);
        $params = $stmt->fetch();
        
        if (!$params) {
            // Paramètres par défaut si aucun paramètre spécifique
            $stmt = $this->pdo->prepare("
                SELECT * FROM parametres_paie 
                WHERE id_niveau = 0 AND type_employe = ?
                LIMIT 1
            ");
            $stmt->execute([$type]);
            $params = $stmt->fetch();
            
            if (!$params) {
                return [
                    'taux_horaire' => 0,
                    'salaire_fixe' => 0,
                    'penalite_retard_minute' => 0,
                    'seuil_retard_annulation' => 10
                ];
            }
        }
        
        return $params;
    }
    
    /**
     * Récupère les présences d'un employé pour le mois
     */
    private function getPresencesEmploye($id_employe, $type_employe) {
        $stmt = $this->pdo->prepare("
            SELECT 
                p.id_presence,
                p.date_jour,
                p.date_presence,
                p.heure_depart,
                p.heure_arrivee,
                p.duree,
                p.statut,
                p.minutes_retard,
                p.heures_validees,
                p.heures_annulees,
                CASE 
                    WHEN TIME(p.date_presence) > '07:30:00' 
                    THEN TIMESTAMPDIFF(MINUTE, '07:30:00', p.date_presence)
                    ELSE 0
                END as minutes_retard_calc
            FROM presences p
            WHERE p.id_utilisateur = ?
                AND p.type_employe = ?
                AND MONTH(p.date_jour) = ?
                AND YEAR(p.date_jour) = ?
                AND p.statut IN ('PRESENT', 'RETARD')
            ORDER BY p.date_jour ASC
        ");
        $stmt->execute([$id_employe, $type_employe, $this->mois, $this->annee]);
        return $stmt->fetchAll();
    }
    
    /**
     * Calcule les heures pour un enseignant
     */
    private function calculerHeuresEnseignant($presences, $type_contrat, $params, $enseignant) {
        $total_heures = 0;
        $total_retard_minutes = 0;
        $heures_annulees = 0;
        $penalites = 0;
        $salaire_base = 0;
        $taux_horaire = $params['taux_horaire'] ?? 0;
        $salaire_fixe = $params['salaire_fixe'] ?? 0;
        $seuil_retard = $params['seuil_retard_annulation'] ?? 10;
        $penalite_par_minute = $params['penalite_retard_minute'] ?? 0;
        
        // Si salaire_fixe est 0, essayer de récupérer depuis l'enseignant
        if ($salaire_fixe == 0 && isset($enseignant['salaire_base'])) {
            $salaire_fixe = $enseignant['salaire_base'];
        }
        
        $details_heures = [];
        
        if (empty($presences)) {
            // Aucune présence, salaire = 0 sauf si contrat permanent avec salaire fixe
            if ($type_contrat === 'PERMANENT' && $salaire_fixe > 0) {
                return [
                    'type_contrat' => $type_contrat,
                    'heures_travaillees' => 0,
                    'heures_annulees' => 0,
                    'minutes_retard' => 0,
                    'heures_retard' => 0,
                    'salaire_base' => $salaire_fixe,
                    'salaire_brut' => $salaire_fixe,
                    'salaire_net' => $salaire_fixe,
                    'penalites' => 0,
                    'details' => []
                ];
            }
            return [
                'type_contrat' => $type_contrat,
                'heures_travaillees' => 0,
                'heures_annulees' => 0,
                'minutes_retard' => 0,
                'heures_retard' => 0,
                'salaire_base' => 0,
                'salaire_brut' => 0,
                'salaire_net' => 0,
                'penalites' => 0,
                'details' => []
            ];
        }
        
        foreach ($presences as $presence) {
            $date = $presence['date_jour'];
            $minutes_retard = $presence['minutes_retard'] ?? $presence['minutes_retard_calc'] ?? 0;
            $duree = $presence['duree'] ?? 0;
            
            // Si la durée n'est pas définie, on la calcule
            if ($duree == 0 && !empty($presence['heure_depart'])) {
                $arrivee = new DateTime($presence['date_presence']);
                $depart = new DateTime($presence['heure_depart']);
                $diff = $depart->getTimestamp() - $arrivee->getTimestamp();
                $duree = round($diff / 3600, 2);
            }
            
            // Si toujours 0, on considère 8h par défaut (journée complète)
            if ($duree == 0) {
                $duree = 8;
            }
            
            if ($type_contrat === 'PRESTATAIRE' || $type_contrat === 'VACATAIRE') {
                // Pour les vacataires : paiement à l'heure avec règle des 10 minutes
                if ($minutes_retard > $seuil_retard) {
                    // Plus de 10 min de retard : 1ère heure annulée
                    $heures_annulees += 1;
                    $heures_validees = max(0, $duree - 1);
                } else {
                    $heures_validees = $duree;
                }
                
                $total_heures += $heures_validees;
                $salaire_base += $heures_validees * $taux_horaire;
                
            } else {
                // Pour les permanents : salaire fixe avec pénalités
                $total_retard_minutes += $minutes_retard;
                
                // Si plus de 10 min, l'heure est annulée pour les permanents aussi
                if ($minutes_retard > $seuil_retard) {
                    $heures_annulees += 1;
                }
                
                $salaire_base = $salaire_fixe;
                $penalites = $total_retard_minutes * $penalite_par_minute;
            }
            
            // Stocker le détail
            $details_heures[] = [
                'date' => $date,
                'duree' => $duree,
                'minutes_retard' => $minutes_retard,
                'heures_validees' => $heures_validees ?? $duree,
                'heures_annulees' => $heures_annulees,
                'statut' => $presence['statut']
            ];
        }
        
        // Calcul du salaire net
        if ($type_contrat === 'PRESTATAIRE' || $type_contrat === 'VACATAIRE') {
            $salaire_brut = $salaire_base;
        } else {
            $salaire_brut = $salaire_fixe;
            $salaire_base = $salaire_fixe;
        }
        
        $salaire_net = max(0, $salaire_brut - $penalites);
        
        return [
            'type_contrat' => $type_contrat,
            'heures_travaillees' => $total_heures,
            'heures_annulees' => $heures_annulees,
            'minutes_retard' => $total_retard_minutes,
            'heures_retard' => $total_retard_minutes / 60,
            'salaire_base' => $salaire_base,
            'salaire_brut' => $salaire_brut,
            'salaire_net' => $salaire_net,
            'penalites' => $penalites,
            'details' => $details_heures
        ];
    }
    
    /**
     * Calcule les heures pour le personnel administratif
     */
    private function calculerHeuresPersonnel($presences, $personnel) {
        $total_heures = 0;
        $total_minutes_retard = 0;
        $salaire_fixe = $personnel['salaire_fixe'] ?? 0;
        $penalite_par_minute = $personnel['penalite_retard_minute'] ?? 0;
        $seuil_retard = 10; // Seuil par défaut pour le personnel
        
        $details_heures = [];
        
        if (empty($presences)) {
            return [
                'type_contrat' => 'PERMANENT',
                'heures_travaillees' => 0,
                'heures_retard' => 0,
                'minutes_retard' => 0,
                'salaire_base' => 0,
                'salaire_brut' => 0,
                'salaire_net' => 0,
                'penalites' => 0,
                'details' => []
            ];
        }
        
        foreach ($presences as $presence) {
            $duree = $presence['duree'] ?? 0;
            $minutes_retard = $presence['minutes_retard'] ?? $presence['minutes_retard_calc'] ?? 0;
            
            // Si la durée n'est pas définie, on la calcule
            if ($duree == 0 && !empty($presence['heure_depart'])) {
                $arrivee = new DateTime($presence['date_presence']);
                $depart = new DateTime($presence['heure_depart']);
                $diff = $depart->getTimestamp() - $arrivee->getTimestamp();
                $duree = round($diff / 3600, 2);
            }
            
            // Si toujours 0, on considère 8h par défaut
            if ($duree == 0) {
                $duree = 8;
            }
            
            // Pour le personnel, on compte toutes les heures travaillées
            $total_heures += $duree;
            $total_minutes_retard += $minutes_retard;
            
            $details_heures[] = [
                'date' => $presence['date_jour'],
                'duree' => $duree,
                'minutes_retard' => $minutes_retard,
                'heures_validees' => $duree,
                'heures_annulees' => 0,
                'statut' => $presence['statut']
            ];
        }
        
        $penalites = $total_minutes_retard * $penalite_par_minute;
        $salaire_net = max(0, $salaire_fixe - $penalites);
        
        return [
            'type_contrat' => 'PERMANENT',
            'heures_travaillees' => $total_heures,
            'heures_retard' => $total_minutes_retard / 60,
            'minutes_retard' => $total_minutes_retard,
            'salaire_base' => $salaire_fixe,
            'salaire_brut' => $salaire_fixe,
            'salaire_net' => $salaire_net,
            'penalites' => $penalites,
            'details' => $details_heures
        ];
    }
    
    /**
     * Vérifie si une fiche existe déjà
     */
    private function getFicheExistante($id_employe, $type) {
        $stmt = $this->pdo->prepare("
            SELECT id_fiche FROM fiches_paie 
            WHERE id_utilisateur = ? AND mois = ? AND annee = ? AND type_employe = ?
        ");
        $stmt->execute([$id_employe, $this->mois, $this->annee, $type]);
        $result = $stmt->fetch();
        return $result['id_fiche'] ?? null;
    }
    
    /**
     * Crée une nouvelle fiche de paie (PUBLIC)
     */
    public function createFichePaie($id_employe, $type_employe, $donnees) {
        $stmt = $this->pdo->prepare("
            INSERT INTO fiches_paie (
                id_utilisateur, mois, annee, type_employe,
                heures_travaillees, heures_retard, heures_annulees,
                minutes_retard,
                salaire_base, penalites_retard, salaire_brut, salaire_net,
                statut, date_generation
            ) VALUES (
                :id_utilisateur, :mois, :annee, :type_employe,
                :heures_travaillees, :heures_retard, :heures_annulees,
                :minutes_retard,
                :salaire_base, :penalites, :salaire_brut, :salaire_net,
                'EN_ATTENTE', :date_generation
            )
        ");
        
        $stmt->execute([
            ':id_utilisateur' => $id_employe,
            ':mois' => $this->mois,
            ':annee' => $this->annee,
            ':type_employe' => $type_employe,
            ':heures_travaillees' => $donnees['heures_travaillees'] ?? 0,
            ':heures_retard' => $donnees['heures_retard'] ?? 0,
            ':heures_annulees' => $donnees['heures_annulees'] ?? 0,
            ':minutes_retard' => $donnees['minutes_retard'] ?? 0,
            ':salaire_base' => $donnees['salaire_base'] ?? 0,
            ':penalites' => $donnees['penalites'] ?? 0,
            ':salaire_brut' => $donnees['salaire_brut'] ?? 0,
            ':salaire_net' => $donnees['salaire_net'] ?? 0,
            ':date_generation' => date('Y-m-d')
        ]);
        
        $fiche_id = $this->pdo->lastInsertId();
        
        // Ajouter les détails journaliers
        if (!empty($donnees['details'])) {
            $this->ajouterDetailsHeures($fiche_id, $donnees['details']);
        }
        
        return $fiche_id;
    }
    
    /**
     * Met à jour une fiche existante
     */
    private function updateFichePaie($fiche_id, $donnees) {
        $stmt = $this->pdo->prepare("
            UPDATE fiches_paie SET
                heures_travaillees = :heures_travaillees,
                heures_retard = :heures_retard,
                heures_annulees = :heures_annulees,
                minutes_retard = :minutes_retard,
                salaire_base = :salaire_base,
                penalites_retard = :penalites,
                salaire_brut = :salaire_brut,
                salaire_net = :salaire_net,
                updated_at = CURRENT_TIMESTAMP
            WHERE id_fiche = :id_fiche
        ");
        
        $stmt->execute([
            ':id_fiche' => $fiche_id,
            ':heures_travaillees' => $donnees['heures_travaillees'] ?? 0,
            ':heures_retard' => $donnees['heures_retard'] ?? 0,
            ':heures_annulees' => $donnees['heures_annulees'] ?? 0,
            ':minutes_retard' => $donnees['minutes_retard'] ?? 0,
            ':salaire_base' => $donnees['salaire_base'] ?? 0,
            ':penalites' => $donnees['penalites'] ?? 0,
            ':salaire_brut' => $donnees['salaire_brut'] ?? 0,
            ':salaire_net' => $donnees['salaire_net'] ?? 0
        ]);
        
        // Mettre à jour les détails
        $this->supprimerDetailsHeures($fiche_id);
        if (!empty($donnees['details'])) {
            $this->ajouterDetailsHeures($fiche_id, $donnees['details']);
        }
        
        return $fiche_id;
    }
    
    /**
     * Ajoute les détails journaliers
     */
    private function ajouterDetailsHeures($fiche_id, $details) {
        $stmt = $this->pdo->prepare("
            INSERT INTO detail_heures_journalieres (
                id_fiche, date_jour, duree, statut, minutes_retard, 
                heures_validees, heures_annulees
            ) VALUES (
                :id_fiche, :date_jour, :duree, :statut, :minutes_retard, 
                :heures_validees, :heures_annulees
            )
        ");
        
        foreach ($details as $detail) {
            $stmt->execute([
                ':id_fiche' => $fiche_id,
                ':date_jour' => $detail['date'],
                ':duree' => $detail['duree'] ?? 0,
                ':statut' => $detail['statut'] ?? 'present',
                ':minutes_retard' => $detail['minutes_retard'] ?? 0,
                ':heures_validees' => $detail['heures_validees'] ?? $detail['duree'] ?? 0,
                ':heures_annulees' => $detail['heures_annulees'] ?? 0
            ]);
        }
    }
    
    /**
     * Supprime les détails d'une fiche
     */
    private function supprimerDetailsHeures($fiche_id) {
        $stmt = $this->pdo->prepare("DELETE FROM detail_heures_journalieres WHERE id_fiche = ?");
        $stmt->execute([$fiche_id]);
    }
    
    /**
     * Récupère la fiche de paie d'un employé
     */
    public function getFichePaie($id_employe, $type_employe = null) {
        $sql = "
            SELECT 
                f.*
            FROM fiches_paie f
            WHERE f.id_utilisateur = ? AND f.mois = ? AND f.annee = ?
        ";
        
        if ($type_employe) {
            $sql .= " AND f.type_employe = ?";
            $stmt = $this->pdo->prepare($sql);
            $stmt->execute([$id_employe, $this->mois, $this->annee, $type_employe]);
        } else {
            $stmt = $this->pdo->prepare($sql);
            $stmt->execute([$id_employe, $this->mois, $this->annee]);
        }
        
        $fiche = $stmt->fetch();
        
        // Ajouter le nom de l'employé depuis sa table
        if ($fiche) {
            if ($fiche['type_employe'] === 'enseignant') {
                $stmt2 = $this->pdo->prepare("SELECT nom, prenom FROM enseignants WHERE id_enseignant = ?");
                $stmt2->execute([$id_employe]);
                $employe = $stmt2->fetch();
            } else {
                $stmt2 = $this->pdo->prepare("SELECT nom, prenom FROM personnel_administratif WHERE id_personnel = ?");
                $stmt2->execute([$id_employe]);
                $employe = $stmt2->fetch();
            }
            if ($employe) {
                $fiche['nom'] = $employe['nom'];
                $fiche['prenom'] = $employe['prenom'];
            }
        }
        
        return $fiche;
    }
    
    /**
     * Récupère toutes les fiches de paie du mois
     */
    public function getAllFichesPaie() {
        // Récupérer les fiches avec les noms depuis les tables respectives
        $sql = "
            SELECT 
                f.*
            FROM fiches_paie f
            WHERE f.mois = ? AND f.annee = ?
            ORDER BY f.type_employe, f.id_utilisateur
        ";
        
        $stmt = $this->pdo->prepare($sql);
        $stmt->execute([$this->mois, $this->annee]);
        $fiches = $stmt->fetchAll();
        
        // Ajouter les noms depuis les tables respectives
        foreach ($fiches as &$fiche) {
            if ($fiche['type_employe'] === 'enseignant') {
                $stmt2 = $this->pdo->prepare("SELECT nom, prenom FROM enseignants WHERE id_enseignant = ?");
                $stmt2->execute([$fiche['id_utilisateur']]);
                $employe = $stmt2->fetch();
                if ($employe) {
                    $fiche['nom'] = $employe['nom'];
                    $fiche['prenom'] = $employe['prenom'];
                }
                // Récupérer le cycle
                $stmt3 = $this->pdo->prepare("
                    SELECT n.libelle as cycle 
                    FROM enseignants e
                    LEFT JOIN niveaux n ON e.id_niveau = n.id_niveau
                    WHERE e.id_enseignant = ?
                ");
                $stmt3->execute([$fiche['id_utilisateur']]);
                $cycle = $stmt3->fetch();
                $fiche['cycle'] = $cycle['cycle'] ?? null;
                
            } else {
                $stmt2 = $this->pdo->prepare("SELECT nom, prenom FROM personnel_administratif WHERE id_personnel = ?");
                $stmt2->execute([$fiche['id_utilisateur']]);
                $employe = $stmt2->fetch();
                if ($employe) {
                    $fiche['nom'] = $employe['nom'];
                    $fiche['prenom'] = $employe['prenom'];
                }
                $fiche['cycle'] = null;
            }
            
            // Ajouter statut_emploi par défaut
            $fiche['statut_emploi'] = 'PERMANENT';
        }
        
        return $fiches;
    }
    
    /**
     * Génère un récapitulatif mensuel
     */
    public function getRecapitulatifMensuel() {
        $stmt = $this->pdo->prepare("
            SELECT 
                COUNT(*) as total_employes,
                SUM(heures_travaillees) as total_heures,
                SUM(salaire_brut) as total_brut,
                SUM(salaire_net) as total_net,
                SUM(penalites_retard) as total_penalites,
                SUM(montant_paye) as total_paye,
                SUM(reste) as total_reste,
                COUNT(CASE WHEN statut = 'PAYE' THEN 1 END) as payes,
                COUNT(CASE WHEN statut = 'PARTIEL' THEN 1 END) as partiels,
                COUNT(CASE WHEN statut = 'EN_ATTENTE' THEN 1 END) as en_attente
            FROM fiches_paie
            WHERE mois = ? AND annee = ?
        ");
        $stmt->execute([$this->mois, $this->annee]);
        return $stmt->fetch();
    }
}

// Si le fichier est appelé directement (pas via inclusion)
// On garde la fonction existante pour la compatibilité
if (!function_exists('calculerPaieEnseignant')) {
    /**
     * Calcule le salaire mensuel d'un enseignant (Permanent ou Prestataire/Vacataire)
     * Fonction legacy pour compatibilité
     */
    function calculerPaieEnseignant($id_enseignant, $mois, $annee, $pdo) {
        $gestion = new GestionPaie($pdo, $mois, $annee);
        
        // Récupérer l'enseignant
        $stmt = $pdo->prepare("SELECT * FROM enseignants WHERE id_enseignant = ?");
        $stmt->execute([$id_enseignant]);
        $enseignant = $stmt->fetch();
        
        if (!$enseignant) {
            return null;
        }
        
        // Utiliser la méthode publique
        $resultat = $gestion->genererFicheEnseignantPublic($enseignant);
        
        // Convertir en format attendu par l'ancienne fonction
        return [
            'type_contrat' => $enseignant['statut_emploi'] ?? 'PERMANENT',
            'heures_validees' => $resultat['heures_travaillees'],
            'heures_annulees' => $resultat['heures_annulees'] ?? 0,
            'salaire_base' => $resultat['salaire_base'],
            'penalites' => $resultat['penalites'] ?? 0,
            'salaire_brut' => $resultat['salaire_brut'],
            'salaire_net' => $resultat['salaire_net']
        ];
    }
}
?>