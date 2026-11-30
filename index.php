<?php
if (($_GET['page'] ?? '') !== 'checkout') {
    require __DIR__ . '/dashboard.php';
    exit;
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport"
          content="width=device-width, initial-scale=1.0">
    <title>Wayback Public Library - Checkout</title>
    <link rel="stylesheet" href="style/style.css">
</head>
<body>

<header class="site-header">
    <h1>Wayback Public Library</h1>
    <h4>Checkout Library Items</h4>
    <?php require __DIR__ . '/includes/navigation.php'; ?>
</header>

<main class="page-container">

    <section class="lookup-card">
        <h3>Find Patron</h3>

        <form id="patronForm">
            <label for="patronID">Patron ID</label>
            <div class="input-row">
                <input type="number"
                       id="patronID"
                       name="patronID"
                       min="1"
                       required
                       placeholder="Enter Patron ID">
                <button type="submit">Find Patron</button>
            </div>
        </form>

        <div class="result-box" id="patronResult" hidden>
            <p><strong>Name:</strong>
                <span data-field="name"></span></p>
            <p><strong>Membership Expiration:</strong>
                <span data-field="expiration"></span></p>
            <p><strong>Email:</strong>
                <span data-field="email"></span></p>
            <p><strong>Phone:</strong>
                <span data-field="phone_number"></span></p>
            <p><strong>Active Checkouts:</strong>
                <span data-field="activeCheckouts"></span></p>
            <p><strong>Outstanding Fines:</strong>
                <span data-field="outstandingFines"></span></p>
            <p><strong>Eligibility:</strong>
                <span data-field="eligibility"></span></p>
        </div>

        <p id="patronLookupMessage"
           class="operation-message"
           role="status"
           hidden></p>
    </section>

    <section class="lookup-card">
        <h3>Add Items to Checkout</h3>

        <form id="itemForm">
            <label for="itemCopyID">Item Copy ID</label>
            <div class="input-row">
                <input type="number"
                       id="itemCopyID"
                       name="itemCopyID"
                       min="1"
                       required
                       placeholder="Scan or enter Item Copy ID">
                <button type="submit">Add to Queue</button>
            </div>
        </form>

        <p id="itemLookupMessage"
           class="operation-message"
           role="status"
           hidden></p>
    </section>

    <section class="lookup-card">
        <h3>Checkout Queue</h3>

        <p>
            Selected patron:
            <strong id="selectedPatron">None</strong>
        </p>

        <p id="checkoutCapacity">
            Select a patron to begin.
        </p>

        <div class="table-container">
            <table>
                <thead>
                    <tr>
                        <th>Copy ID</th>
                        <th>Title</th>
                        <th>Author</th>
                        <th>Item Type</th>
                        <th>Branch</th>
                        <th>Action</th>
                    </tr>
                </thead>
                <tbody id="checkoutQueue"></tbody>
            </table>
        </div>

        <p id="checkoutMessage"
           class="operation-message"
           role="status"
           hidden></p>

        <div class="input-row">
            <button type="button"
                    id="clearQueue"
                    disabled>
                Clear Queue
            </button>

            <button type="button"
                    class="primary-button"
                    id="recordCheckout"
                    disabled>
                Review Checkout
            </button>
        </div>

        <div id="checkoutConfirmation"
             class="operation-confirmation"
             hidden>
            <h3>Confirm Checkout</h3>
            <p id="confirmationText"></p>

            <div class="input-row">
                <button type="button"
                        id="cancelCheckout">
                    Go Back
                </button>

                <button type="button"
                        class="primary-button"
                        id="confirmCheckout">
                    Confirm Checkout
                </button>
            </div>
        </div>
    </section>

    <section class="lookup-card"
             id="checkoutReceipt"
             hidden>
        <h3>Checkout Completed</h3>

        <div class="table-container">
            <table>
                <thead>
                    <tr>
                        <th>Checkout ID</th>
                        <th>Copy ID</th>
                        <th>Title</th>
                        <th>Checkout Date</th>
                        <th>Due Date</th>
                    </tr>
                </thead>
                <tbody id="receiptRows"></tbody>
            </table>
        </div>
    </section>

    <section class="current-checkouts">
        <div class="table-heading">
            <h2>Current Checkouts</h2>
        </div>

        <div class="table-container">
            <table>
                <thead>
                    <tr>
                        <th>Checkout ID</th>
                        <th>Patron</th>
                        <th>Title</th>
                        <th>Author</th>
                        <th>Item Copy ID</th>
                        <th>Item Type</th>
                        <th>Home Branch</th>
                        <th>Checkout Date</th>
                        <th>Due Date</th>
                        <th>Renewals</th>
                    </tr>
                </thead>
                <tbody id="checkoutsBody"></tbody>
            </table>
        </div>
    </section>

</main>

<script src="js/checkout.js?v=20261130-3" defer></script>
<footer class="site-footer" aria-hidden="true"></footer>

</body>
</html>