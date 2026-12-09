<?php

// Crée (ou met à jour) un compte administrateur pour une installation locale.
// Lancé dans le container par les scripts d'installation locale :
//   ADMIN_EMAIL=... ADMIN_NAME=... ADMIN_PASSWORD=... php docker/local/create-admin.php
// Le mot de passe est transmis par variable d'environnement, jamais en argument.
// Avec --count, affiche seulement le nombre de comptes administrateurs.

if (in_array('--count', $argv, true)) {
    $pdo = new PDO('sqlite:/app/data/sf_3il_programmes_experts_rncp.db');
    echo (int) $pdo->query("SELECT COUNT(*) FROM app_user WHERE roles LIKE '%ROLE_ADMIN%'")->fetchColumn();
    exit(0);
}

$email = strtolower(trim((string) getenv('ADMIN_EMAIL')));
$name = trim((string) getenv('ADMIN_NAME'));
$password = (string) getenv('ADMIN_PASSWORD');

if (!filter_var($email, FILTER_VALIDATE_EMAIL) || '' === $name || strlen($password) < 8) {
    fwrite(STDERR, "Paramètres invalides : e-mail valide, nom non vide et mot de passe d'au moins 8 caractères requis.\n");
    exit(1);
}

$pdo = new PDO('sqlite:/app/data/sf_3il_programmes_experts_rncp.db');
$pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);

// Le hasher Symfony "auto" sait vérifier les empreintes bcrypt.
$hash = password_hash($password, PASSWORD_BCRYPT);
$now = (new DateTimeImmutable())->format('Y-m-d H:i:s');

$select = $pdo->prepare('SELECT id FROM app_user WHERE email = :email');
$select->execute(['email' => $email]);
$id = $select->fetchColumn();

if (false === $id) {
    $stmt = $pdo->prepare(
        'INSERT INTO app_user (email, full_name, roles, password, is_active, is_accepted, created_at, updated_at)
         VALUES (:email, :name, :roles, :password, 1, 1, :now, :now)'
    );
    $stmt->execute(['email' => $email, 'name' => $name, 'roles' => '["ROLE_ADMIN"]', 'password' => $hash, 'now' => $now]);
    echo "Compte administrateur créé : $email\n";
} else {
    $stmt = $pdo->prepare(
        'UPDATE app_user SET full_name = :name, roles = :roles, password = :password,
         is_active = 1, is_accepted = 1, updated_at = :now WHERE id = :id'
    );
    $stmt->execute(['name' => $name, 'roles' => '["ROLE_ADMIN"]', 'password' => $hash, 'now' => $now, 'id' => $id]);
    echo "Compte existant mis à jour en administrateur : $email\n";
}
