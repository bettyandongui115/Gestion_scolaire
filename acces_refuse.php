<?php
// acces_refuse.php - Page d'accès refusé
session_start();
?>
<!DOCTYPE html>
<html lang="fr">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Accès refusé - Centre Scolaire Henri Asnath</title>
    <link href="https://cdnjs.cloudflare.com/ajax/libs/bootstrap/5.3.0/css/bootstrap.min.css" rel="stylesheet">
    <link href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.0/css/all.min.css" rel="stylesheet">
    <style>
        body {
            font-family: 'Segoe UI', sans-serif;
            min-height: 100vh;
            display: flex;
            align-items: center;
            justify-content: center;
            background: #f8f9fa;
        }
        .error-card {
            max-width: 500px;
            text-align: center;
            padding: 40px;
        }
        .error-icon {
            font-size: 5rem;
            color: #dc3545;
            margin-bottom: 20px;
        }
    </style>
</head>
<body>
    <div class="error-card">
        <div class="error-icon"><i class="fas fa-ban"></i></div>
        <h1 class="display-5 fw-bold">Accès refusé</h1>
        <p class="text-muted">Vous n'avez pas les droits nécessaires pour accéder à cette page.</p>
        <div class="mt-4">
            <a href="admin.php" class="btn btn-primary">
                <i class="fas fa-home"></i> Retour au dashboard
            </a>
            <a href="logout.php" class="btn btn-outline-danger ms-2">
                <i class="fas fa-sign-out-alt"></i> Déconnexion
            </a>
        </div>
    </div>
</body>
</html>