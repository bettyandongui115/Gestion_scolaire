<!-- C:\xampp3\htdocs\CSHA\views\manager\dashboard.php -->
<?php
// Ce fichier contient le HTML du tableau de bord
// Il est inclus depuis gestionnaire_dashboard.php
?>
<!DOCTYPE html>
<html lang="fr">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Tableau de bord - Gestionnaire</title>
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.0/css/all.min.css">
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/css/bootstrap.min.css" rel="stylesheet">
    <script src="https://cdn.jsdelivr.net/npm/chart.js"></script>
</head>
<body>
    <div class="container-fluid">
        <div class="row">
            <div class="col-12">
                <h1 class="mt-4">Tableau de bord - <?= htmlspecialchars($manager_name) ?></h1>
                
                <!-- KPI Cards -->
                <div class="row mt-4">
                    <div class="col-md-3">
                        <div class="card text-white bg-primary">
                            <div class="card-body">
                                <h5 class="card-title">Enseignants à payer</h5>
                                <h2><?= number_format($paymentStats['teachers_to_pay'] ?? 0) ?></h2>
                                <small><?= number_format($paymentStats['paid_count'] ?? 0) ?> payés / <?= number_format($paymentStats['total_teachers'] ?? 0) ?> total</small>
                            </div>
                        </div>
                    </div>
                    <div class="col-md-3">
                        <div class="card text-white bg-success">
                            <div class="card-body">
                                <h5 class="card-title">Montant à décaisser</h5>
                                <h2><?= number_format($paymentStats['total_amount_pending'] ?? 0, 0, ',', ' ') ?> FCFA</h2>
                                <small><?= number_format($paymentStats['total_amount_disbursed'] ?? 0, 0, ',', ' ') ?> FCFA déjà décaissés</small>
                            </div>
                        </div>
                    </div>
                    <div class="col-md-3">
                        <div class="card text-white bg-warning">
                            <div class="card-body">
                                <h5 class="card-title">Solde de caisse</h5>
                                <h2><?= number_format($cashBalance ?? 0, 0, ',', ' ') ?> FCFA</h2>
                                <small><?= ($cashBalance ?? 0) < 100000 ? '⚠️ Solde bas' : '✅ Suffisant' ?></small>
                            </div>
                        </div>
                    </div>
                    <div class="col-md-3">
                        <div class="card text-white bg-info">
                            <div class="card-body">
                                <h5 class="card-title">Paiements aujourd'hui</h5>
                                <h2><?= number_format($paymentStats['paid_today'] ?? 0) ?></h2>
                                <small><?= number_format($paymentStats['total_amount_today'] ?? 0, 0, ',', ' ') ?> FCFA décaissés</small>
                            </div>
                        </div>
                    </div>
                </div>

                <!-- Alertes -->
                <?php if (!empty($alerts)): ?>
                <div class="row mt-3">
                    <div class="col-12">
                        <?php foreach ($alerts as $alert): ?>
                        <div class="alert alert-<?= $alert['type'] ?> alert-dismissible fade show">
                            <i class="fas <?= $alert['icon'] ?? 'fa-info-circle' ?>"></i>
                            <?= htmlspecialchars($alert['message']) ?>
                            <?php if (!empty($alert['link']) && $alert['link'] !== '#'): ?>
                                <a href="<?= $alert['link'] ?>" class="alert-link">Voir détails →</a>
                            <?php endif; ?>
                            <button type="button" class="btn-close" data-bs-dismiss="alert"></button>
                        </div>
                        <?php endforeach; ?>
                    </div>
                </div>
                <?php endif; ?>

                <!-- Graphique -->
                <div class="row mt-4">
                    <div class="col-12">
                        <div class="card">
                            <div class="card-header">
                                <h5><i class="fas fa-chart-bar"></i> Évolution des paiements</h5>
                            </div>
                            <div class="card-body">
                                <canvas id="paymentChart" height="300"></canvas>
                            </div>
                        </div>
                    </div>
                </div>

                <!-- Liste des enseignants -->
                <div class="row mt-4">
                    <div class="col-12">
                        <div class="card">
                            <div class="card-header">
                                <h5><i class="fas fa-chalkboard-teacher"></i> Enseignants à payer</h5>
                            </div>
                            <div class="card-body table-responsive">
                                <table class="table table-hover">
                                    <thead>
                                        <tr>
                                            <th>Code</th>
                                            <th>Nom</th>
                                            <th>Matière</th>
                                            <th>Montant</th>
                                            <th>Action</th>
                                        </tr>
                                    </thead>
                                    <tbody>
                                        <?php foreach ($teachersToPay as $teacher): ?>
                                        <tr>
                                            <td><?= htmlspecialchars($teacher['code_enseignant'] ?? '') ?></td>
                                            <td><?= htmlspecialchars(($teacher['prenom'] ?? '') . ' ' . ($teacher['nom'] ?? '')) ?></td>
                                            <td><?= htmlspecialchars($teacher['matiere'] ?? '') ?></td>
                                            <td><strong><?= number_format($teacher['montant_a_payer'] ?? 0, 0, ',', ' ') ?> FCFA</strong></td>
                                            <td>
                                                <button class="btn btn-sm btn-primary" onclick="alert('Paiement à implémenter')">
                                                    <i class="fas fa-hand-holding-usd"></i> Payer
                                                </button>
                                            </td>
                                        </tr>
                                        <?php endforeach; ?>
                                    </tbody>
                                </table>
                            </div>
                        </div>
                    </div>
                </div>
            </div>
        </div>
    </div>

    <script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/js/bootstrap.bundle.min.js"></script>
    <script>
        // Graphique
        const ctx = document.getElementById('paymentChart').getContext('2d');
        new Chart(ctx, {
            type: 'bar',
            data: {
                labels: <?= json_encode($chartData['labels'] ?? []) ?>,
                datasets: [
                    {
                        label: 'Montant décaissé (FCFA)',
                        data: <?= json_encode($chartData['amounts'] ?? []) ?>,
                        backgroundColor: 'rgba(102, 126, 234, 0.8)',
                        borderColor: 'rgba(102, 126, 234, 1)',
                        borderWidth: 2
                    },
                    {
                        label: "Nombre d'enseignants payés",
                        data: <?= json_encode($chartData['counts'] ?? []) ?>,
                        backgroundColor: 'rgba(245, 87, 108, 0.8)',
                        borderColor: 'rgba(245, 87, 108, 1)',
                        borderWidth: 2
                    }
                ]
            },
            options: {
                responsive: true,
                maintainAspectRatio: false,
                plugins: {
                    legend: {
                        position: 'top'
                    }
                },
                scales: {
                    y: {
                        beginAtZero: true
                    }
                }
            }
        });
    </script>
</body>
</html>