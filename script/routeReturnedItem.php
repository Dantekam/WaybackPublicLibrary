<?php
if (isset($_POST['branchID']) &&
    !isset($_POST['returnBranchID'])) {
    $_POST['returnBranchID'] = $_POST['branchID'];
}

require __DIR__ . '/returnItem.php';