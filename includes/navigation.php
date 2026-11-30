
<?php

$currentPage = basename($_SERVER['SCRIPT_NAME'] ?? '');

if ($currentPage === 'index.php') {
    $currentPage = ($_GET['page'] ?? '') === 'checkout'
        ? 'index.php?page=checkout'
        : 'dashboard.php';
}

$navigation = [
    'dashboard.php' => 'Dashboard',
    'patron.php' => 'Patrons',
    'index.php?page=checkout' => 'Checkout',
    'checkin.php' => 'Check-in',
    'renewal.php' => 'Renewals',
    'reservations.php' => 'Reservations',
    'statuses.php' => 'Item Statuses',
    'add-library-item.php' => 'Add Library Item'
];

?>

<nav class="library-nav" aria-label="Library navigation">
    <?php foreach ($navigation as $page => $label): ?>
        <a
            href="<?= htmlspecialchars($page, ENT_QUOTES, 'UTF-8') ?>"
            <?= $currentPage === $page ? 'aria-current="page"' : '' ?>
        >
            <?= htmlspecialchars($label, ENT_QUOTES, 'UTF-8') ?>
        </a>
    <?php endforeach; ?>
</nav>
