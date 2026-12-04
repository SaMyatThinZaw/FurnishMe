<?php
require_once __DIR__ . '/../app/bootstrap.php';

$requestMethod = $_SERVER['REQUEST_METHOD'] ?? 'GET';
$formValues = [
    'name' => '',
    'email' => '',
    'phone' => '',
    'subject' => '',
    'message' => '',
];
$formErrors = [];
$formError = '';
$successMessage = '';
$contactAvailable = false;
$contactAvailabilityError = false;

if ($requestMethod === 'GET' && isset($_SESSION['user_id']) && filter_var($_SESSION['user_id'], FILTER_VALIDATE_INT) !== false) {
    try {
        $accountStatement = $pdo->prepare('SELECT username, email FROM users WHERE id = :user_id LIMIT 1');
        $accountStatement->execute(['user_id' => (int) $_SESSION['user_id']]);
        $account = $accountStatement->fetch(PDO::FETCH_ASSOC);
        if ($account !== false) {
            $formValues['name'] = trim((string) ($account['username'] ?? ''));
            $formValues['email'] = trim((string) ($account['email'] ?? ''));
        }
    } catch (PDOException $exception) {
        error_log('Contact account defaults could not be loaded.');
    }
}

try {
    $contactAvailable = contact_table_available($pdo);
} catch (PDOException $exception) {
    error_log('Contact storage availability check failed.');
    $contactAvailabilityError = true;
}

if ($requestMethod === 'POST') {
    require_abuse_budget('contact');
    foreach (array_keys($formValues) as $field) {
        $postedValue = $_POST[$field] ?? '';
        if (is_array($postedValue)) {
            $formValues[$field] = '';
            $formErrors[$field] = 'This field is invalid.';
            continue;
        }

        $formValues[$field] = trim((string) $postedValue);
    }

    $honeypotValue = array_key_exists('contact_company', $_POST) ? $_POST['contact_company'] : '';
    if (!is_string($honeypotValue) || trim($honeypotValue) !== '') {
        $formError = 'Your message could not be submitted.';
    }

    $csrfToken = $_POST['csrf_token'] ?? null;
    if (!is_string($csrfToken) || !csrf_verify($csrfToken)) {
        $formError = 'Your message could not be submitted. Please refresh and try again.';
        http_response_code(403);
    }

    if ($formError === '') {
        if (contact_submission_cooldown_remaining() > 0) {
            $formError = 'Please wait a moment before sending another message.';
        }
    }

    if ($formError === '') {
        if (!$contactAvailable) {
            $formError = $contactAvailabilityError
                ? 'Message submission is temporarily unavailable. Please try again later.'
                : 'Message submission is temporarily unavailable because the contact inbox is not yet ready.';
        }
    }

    if ($formError === '') {
        if ($formValues['name'] === '') {
            $formErrors['name'] = 'Please enter your name.';
        } elseif (mb_strlen($formValues['name']) > 100) {
            $formErrors['name'] = 'Name must be 100 characters or fewer.';
        }

        if ($formValues['email'] === '') {
            $formErrors['email'] = 'Please enter your email address.';
        } elseif (mb_strlen($formValues['email']) > 190) {
            $formErrors['email'] = 'Email must be 190 characters or fewer.';
        } elseif (!filter_var($formValues['email'], FILTER_VALIDATE_EMAIL)) {
            $formErrors['email'] = 'Please enter a valid email address.';
        }

        if ($formValues['subject'] === '') {
            $formErrors['subject'] = 'Please enter a subject.';
        } elseif (mb_strlen($formValues['subject']) > 180) {
            $formErrors['subject'] = 'Subject must be 180 characters or fewer.';
        }

        if ($formValues['message'] === '') {
            $formErrors['message'] = 'Please write your message.';
        } elseif (mb_strlen($formValues['message']) < 5) {
            $formErrors['message'] = 'Message must be at least 5 characters long.';
        } elseif (mb_strlen($formValues['message']) > 5000) {
            $formErrors['message'] = 'Message must be 5,000 characters or fewer.';
        }

        if (($formValues['phone'] !== '') && mb_strlen($formValues['phone']) > 32) {
            $formErrors['phone'] = 'Phone number must be 32 characters or fewer.';
        }
    }

    if ($formError === '' && $formErrors === []) {
        $payload = [
            'name' => $formValues['name'],
            'email' => $formValues['email'],
            'phone' => $formValues['phone'],
            'subject' => $formValues['subject'],
            'message' => $formValues['message'],
        ];

        try {
            if (contact_insert_message($pdo, $payload)) {
                $_SESSION['contact_success_message'] = 'Your message has been received.';
                $_SESSION['contact_message_cooldown_until'] = time() + 30;
                header('Location: ' . app_url('contact.php') . '?status=sent');
                exit;
            }
        } catch (PDOException $exception) {
            error_log('Contact message submission failed.');
        }

        $formError = 'We could not save your message right now. Please try again later.';
    }
}

if (isset($_GET['status']) && $_GET['status'] === 'sent') {
    $successMessage = $_SESSION['contact_success_message'] ?? '';
    unset($_SESSION['contact_success_message']);
}

?>
<!DOCTYPE html>
<html lang="en">

<head>
    <meta charset="UTF-8">
    <meta http-equiv="X-UA-Compatible" content="IE=edge">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Contact</title>
    <?php include(__DIR__ . '/../components/css.php'); ?>
</head>

<body class="contact-page storefront-page">

    <?php include(__DIR__ . '/../components/header.php'); ?>


    <?php include(__DIR__ . '/../components/navbar.php'); ?>


    <main class="contact-main storefront-main">
        <section class="storefront-page-header" aria-labelledby="contact-page-title">
            <h1 class="storefront-page-title" id="contact-page-title">Get in Touch</h1>
            <p class="storefront-page-description">Send us a message about products or orders.</p>
        </section>

        <div class="contact">
            <form method="post" action="contact.php" class="contact-form" aria-labelledby="contact-page-title" novalidate>
                <?php if ($formError !== ''): ?>
                    <p class="contact-form-errors"><?= htmlspecialchars($formError, ENT_QUOTES, 'UTF-8') ?></p>
                <?php endif; ?>
                <?php if ($successMessage !== ''): ?>
                    <p class="contact-success"><?= htmlspecialchars($successMessage, ENT_QUOTES, 'UTF-8') ?></p>
                <?php endif; ?>
                <?php if (!$contactAvailable): ?>
                    <p class="contact-form-errors"><?= $contactAvailabilityError ? 'Message submission is temporarily unavailable. Please try again later.' : 'Message submission is temporarily unavailable because the contact inbox is not yet ready.' ?></p>
                <?php endif; ?>

                <?= csrf_field() ?>
                <div class="contact-honeypot" aria-hidden="true">
                    <label for="contact_company">Leave this blank</label>
                    <input id="contact_company" name="contact_company" type="text" tabindex="-1" autocomplete="off">
                </div>

                <?php if (current_account_role() !== null): ?>
                    <p class="contact-identity-note">You can use different contact details for this message. Your account details will not change.</p>
                <?php endif; ?>

                <div class="contact-form-grid">
                    <div class="contact-field">
                        <label for="contact_name">Name</label>
                        <input id="contact_name" type="text" name="name" value="<?= htmlspecialchars($formValues['name'], ENT_QUOTES, 'UTF-8') ?>" maxlength="100" autocomplete="name" aria-invalid="<?= isset($formErrors['name']) ? 'true' : 'false' ?>"<?= isset($formErrors['name']) ? ' aria-describedby="contact_name_error"' : '' ?>>
                        <?php if (isset($formErrors['name'])): ?><span class="contact-field-error" id="contact_name_error"><?= htmlspecialchars($formErrors['name'], ENT_QUOTES, 'UTF-8') ?></span><?php endif; ?>
                    </div>

                    <div class="contact-field">
                        <label for="contact_email">Email</label>
                        <input id="contact_email" type="email" name="email" value="<?= htmlspecialchars($formValues['email'], ENT_QUOTES, 'UTF-8') ?>" maxlength="190" autocomplete="email" aria-invalid="<?= isset($formErrors['email']) ? 'true' : 'false' ?>"<?= isset($formErrors['email']) ? ' aria-describedby="contact_email_error"' : '' ?>>
                        <?php if (isset($formErrors['email'])): ?><span class="contact-field-error" id="contact_email_error"><?= htmlspecialchars($formErrors['email'], ENT_QUOTES, 'UTF-8') ?></span><?php endif; ?>
                    </div>

                    <div class="contact-field">
                        <label for="contact_phone">Phone Number <span>(Optional)</span></label>
                        <input id="contact_phone" type="tel" name="phone" value="<?= htmlspecialchars($formValues['phone'], ENT_QUOTES, 'UTF-8') ?>" maxlength="32" autocomplete="tel" aria-invalid="<?= isset($formErrors['phone']) ? 'true' : 'false' ?>"<?= isset($formErrors['phone']) ? ' aria-describedby="contact_phone_error"' : '' ?>>
                        <?php if (isset($formErrors['phone'])): ?><span class="contact-field-error" id="contact_phone_error"><?= htmlspecialchars($formErrors['phone'], ENT_QUOTES, 'UTF-8') ?></span><?php endif; ?>
                    </div>

                    <div class="contact-field">
                        <label for="contact_subject">Subject</label>
                        <input id="contact_subject" type="text" name="subject" value="<?= htmlspecialchars($formValues['subject'], ENT_QUOTES, 'UTF-8') ?>" maxlength="180" autocomplete="off" aria-invalid="<?= isset($formErrors['subject']) ? 'true' : 'false' ?>"<?= isset($formErrors['subject']) ? ' aria-describedby="contact_subject_error"' : '' ?>>
                        <?php if (isset($formErrors['subject'])): ?><span class="contact-field-error" id="contact_subject_error"><?= htmlspecialchars($formErrors['subject'], ENT_QUOTES, 'UTF-8') ?></span><?php endif; ?>
                    </div>

                    <div class="contact-field contact-field-wide">
                        <label for="contact_message">Message</label>
                        <textarea id="contact_message" name="message" rows="5" maxlength="5000" aria-invalid="<?= isset($formErrors['message']) ? 'true' : 'false' ?>"<?= isset($formErrors['message']) ? ' aria-describedby="contact_message_error"' : '' ?>><?= htmlspecialchars($formValues['message'], ENT_QUOTES, 'UTF-8') ?></textarea>
                        <?php if (isset($formErrors['message'])): ?><span class="contact-field-error" id="contact_message_error"><?= htmlspecialchars($formErrors['message'], ENT_QUOTES, 'UTF-8') ?></span><?php endif; ?>
                    </div>
                </div>

                <button type="submit" class="contact-submit" <?= !$contactAvailable ? 'disabled' : '' ?>>Send Message</button>
            </form>

            <div class="contact-support">
                <?php $businessInformationTitle = 'Customer Support'; include __DIR__ . '/../components/business_information.php'; ?>
            </div>
        </div>

        <aside class="contact-help" aria-labelledby="contact-help-title">
            <h2 id="contact-help-title">How Can We Help?</h2>
            <div class="contact-help-topics">
                <div class="contact-help-topic">
                    <h3>Product Questions</h3>
                    <p>Ask about furniture details and availability.</p>
                </div>
                <div class="contact-help-topic">
                    <h3>Ordering</h3>
                    <p>Questions about ordering and Cash on Delivery.</p>
                </div>
                <div class="contact-help-topic">
                    <h3>Existing Orders</h3>
                    <p>Review order details and current status in <a href="<?= htmlspecialchars(app_url('orders.php'), ENT_QUOTES, 'UTF-8') ?>">My Orders</a>.</p>
                </div>
            </div>
        </aside>

    </main>

    <?php include(__DIR__ . '/../components/footer.php'); ?>

    <?php include(__DIR__ . '/../components/js.php'); ?>

</body>

</html>
