<?php
// Connexion BDD
$servername = "localhost";
$username = "root";
$password = "";
$dbname = "gestion_ecole";
$conn = new mysqli($servername, $username, $password, $dbname);
if ($conn->connect_error) die("Connexion échouée : " . $conn->connect_error);

// --- Traitement de l'ajout ---
if ($_SERVER['REQUEST_METHOD'] == 'POST') {
    $nom = $_POST['nom'];
    $prenom = $_POST['prenom'];
    $fonction = $_POST['fonction'];
    
    $stmt = $conn->prepare("INSERT INTO personnel (nom, prenom, fonction) VALUES (?, ?, ?)");
    $stmt->bind_param("sss", $nom, $prenom, $fonction);
    if ($stmt->execute()) {
        header("Location: gestion_personnel.php?msg=ajouté");
        exit;
    } else {
        echo "Erreur : " . $conn->error;
    }
}

// --- Traitement de la suppression (Ajouté pour que le bouton rouge fonctionne) ---
if (isset($_GET['delete_id'])) {
    $id_del = intval($_GET['delete_id']);
    $conn->query("DELETE FROM personnel WHERE id_personnel = $id_del");
    header("Location: gestion_personnel.php?msg=supprimé");
    exit;
}

// Récupération de la liste
$result = $conn->query("SELECT * FROM personnel_administratif ORDER BY nom");
?>

<!DOCTYPE html>
<html lang="fr">
<head>
    <meta charset="UTF-8">
    <title>Gestion du Personnel</title>
    <style>
        body { font-family: Arial, sans-serif; margin: 20px; background-color: #f4f4f4; }
        .container { background: white; padding: 20px; border-radius: 8px; box-shadow: 0 0 10px rgba(0,0,0,0.1); max-width: 900px; margin: auto; }
        h2 { color: #333; }
        table { width: 100%; border-collapse: collapse; margin-top: 20px; }
        th, td { border: 1px solid #ddd; padding: 8px; text-align: left; }
        th { background-color: #f2f2f2; }
        tr:nth-child(even) { background-color: #f9f9f9; }
        .btn { padding: 5px 10px; text-decoration: none; color: white; border-radius: 4px; }
        .btn-edit { background-color: #4CAF50; }
        .btn-del { background-color: #f44336; }
        .btn-add { background-color: #008CBA; margin-bottom: 10px; }
        input, button { padding: 5px; margin: 5px; }
        .form-group { margin-bottom: 15px; }
        label { display: inline-block; width: 150px; }
    </style>
</head>
<body>
<div class="container">
    <h2>Gestion du Personnel</h2>
    
    <?php if(isset($_GET['msg'])) echo "<p style='color:green;'>Personnel ".htmlspecialchars($_GET['msg'])." avec succès !</p>"; ?>

    <!-- Formulaire d'ajout -->
    <h3>Ajouter un nouveau membre</h3>
    <form method="POST">
        <div class="form-group">
            <label>Nom :</label>
            <input type="text" name="nom" required>
        </div>
        <div class="form-group">
            <label>Prénom :</label>
            <input type="text" name="prenom" required>
        </div>
        <div class="form-group">
            <label>Fonction :</label>
            <input type="text" name="fonction" placeholder="ex: Comptable, Intendant" required>
        </div>
        <button type="submit" class="btn btn-add">Ajouter</button>
    </form>

    <!-- Tableau de la liste -->
    <h3>Personnel enregistré</h3>
    <table>
        <tr>
            <th>ID</th>
            <th>Nom</th>
            <th>Prénom</th>
            <th>Fonction</th>
            <th>Actions</th>
        </tr>
        <?php while($row = $result->fetch_assoc()): ?>
        <tr>
            <td><?php echo $row['id_personnel']; ?></td>
            <td><?php echo htmlspecialchars($row['nom']); ?></td>
            <td><?php echo htmlspecialchars($row['prenom']); ?></td>
            <td><?php echo htmlspecialchars($row['fonction']); ?></td>
            <td>
                <!-- Lien de suppression fonctionnel -->
                <a href="gestion_personnel.php?delete_id=<?php echo $row['id_personnel']; ?>" class="btn btn-del" onclick="return confirm('Êtes-vous sûr ?')">Supprimer</a>
            </td>
        </tr>
        <?php endwhile; ?>
    </table>
    
    <br>
    <a href="paiements_cantine.php" style="color:#008CBA;">← Retour aux paiements</a>
</div>
</body>
</html>