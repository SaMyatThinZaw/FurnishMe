<?php

const FORM_POST_MAX_BYTES = 64 * 1024;
const PRODUCT_UPLOAD_POST_MAX_BYTES = 6 * 1024 * 1024;

function enforce_post_size(bool $acceptsProductUpload): void
{
    if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
        return;
    }

    $length = $_SERVER['CONTENT_LENGTH'] ?? '';
    if ($length === '' && ($_POST !== [] || $_FILES !== [] || isset($_SERVER['HTTP_TRANSFER_ENCODING']))) {
        reject_form_request(411, 'The submitted form requires a content length.');
    }
    if ($length !== '' && preg_match('/\A[0-9]+\z/', $length) !== 1) {
        reject_form_request(400, 'The submitted form has an invalid content length.');
    }

    $isMultipart = strcasecmp(trim(explode(';', $_SERVER['CONTENT_TYPE'] ?? '', 2)[0]), 'multipart/form-data') === 0;
    $isProductUpload = $acceptsProductUpload && $isMultipart;
    $limit = $isProductUpload ? PRODUCT_UPLOAD_POST_MAX_BYTES : FORM_POST_MAX_BYTES;
    // PHP parses forms before bootstrap. Its own cap can discard both input arrays.
    $parserLimit = ini_parse_quantity((string) ini_get('post_max_size'));
    if ((int) $length > $limit || ($parserLimit > 0 && (int) $length > $parserLimit)) {
        reject_form_request(413, 'The submitted form is too large.');
    }

    if ($isProductUpload && (int) $length > 0) {
        $error = $_FILES['image']['error'] ?? null;
        if (!is_int($error)) {
            reject_form_request(400, 'The product image form could not be read. Please refresh and try again.');
        }
        if ($error === UPLOAD_ERR_INI_SIZE || $error === UPLOAD_ERR_FORM_SIZE) {
            reject_form_request(413, 'The image exceeds the upload size limit.');
        }
    }
}

function reject_form_request(int $status, string $message): never
{
    http_response_code($status);
    header('Content-Type: text/plain; charset=UTF-8');
    header('Cache-Control: no-store');
    exit($message);
}
