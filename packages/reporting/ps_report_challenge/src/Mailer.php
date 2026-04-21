<?php

declare(strict_types=1);

use PHPMailer\PHPMailer\Exception as PHPMailerException;
use PHPMailer\PHPMailer\PHPMailer;
use PHPMailer\PHPMailer\SMTP;

function sendReportEmailsIfRequested(array $request, string $fileName, string $reportUrl): ?array
{
    $mailConfig = $request['mail'] ?? null;

    if (!is_array($mailConfig)) {
        return null;
    }

    $recipients = normalizeMailRecipients($mailConfig['to'] ?? []);

    if ($recipients === []) {
        return null;
    }

    sendReportEmailWithSmtp(
        $recipients,
        buildMailSubject($mailConfig, $fileName),
        buildMailHtml($mailConfig, $fileName, $reportUrl),
        buildMailText($mailConfig, $fileName, $reportUrl)
    );

    return [
        'sent' => true,
        'recipient_count' => count($recipients),
        'recipients' => $recipients,
    ];
}

function normalizeMailRecipients($value): array
{
    if (!is_array($value)) {
        throw new InvalidArgumentException('mail.to must be an array of email addresses.');
    }

    $recipients = [];

    foreach ($value as $email) {
        if (!is_scalar($email)) {
            throw new InvalidArgumentException('mail.to must contain only email strings.');
        }

        $normalized = trim((string)$email);
        if ($normalized === '') {
            continue;
        }

        if (!filter_var($normalized, FILTER_VALIDATE_EMAIL)) {
            throw new InvalidArgumentException("Invalid email address [{$normalized}] in mail.to.");
        }

        $recipients[] = $normalized;
    }

    return array_values(array_unique($recipients));
}

function buildMailSubject(array $mailConfig, string $fileName): string
{
    $subject = trim((string)($mailConfig['subject'] ?? ''));

    return $subject !== '' ? $subject : "Report Ready: {$fileName}";
}

function buildMailHtml(array $mailConfig, string $fileName, string $reportUrl): string
{
    $customBody = trim((string)($mailConfig['body'] ?? ''));

    if ($customBody !== '') {
        return renderMailTemplate($customBody, $fileName, $reportUrl);
    }

    return buildDefaultMailHtml($fileName, $reportUrl);
}

function buildMailText(array $mailConfig, string $fileName, string $reportUrl): string
{
    $customBody = trim((string)($mailConfig['body'] ?? ''));

    $lines = $customBody !== ''
        ? extractTextLinesFromHtml($customBody)
        : ['Your report is ready.', ''];

    $lines[] = 'Report: ' . $fileName;
    $lines[] = 'Download: ' . $reportUrl;

    return implode("\n", $lines);
}

function buildDefaultMailHtml(string $fileName, string $reportUrl): string
{
    $escapedFileName = htmlspecialchars($fileName, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    $escapedUrl = htmlspecialchars($reportUrl, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');

    return '<p>Your report is ready.</p>'
        . '<p>Report: <strong>' . $escapedFileName . '</strong></p>'
        . '<p><a href="' . $escapedUrl . '">Download Report</a></p>';
}

function renderMailTemplate(string $template, string $fileName, string $reportUrl): string
{
    $replacements = [
        '{{url}}' => htmlspecialchars($reportUrl, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'),
        '{{file_name}}' => htmlspecialchars($fileName, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'),
    ];

    return strtr($template, $replacements);
}

function extractTextLinesFromHtml(string $html): array
{
    $text = html_entity_decode(strip_tags($html), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    $text = preg_replace("/\r\n|\r/", "\n", $text) ?? $text;
    $text = preg_replace("/\n{3,}/", "\n\n", $text) ?? $text;
    $text = trim($text);

    if ($text === '') {
        return [];
    }

    return [$text, ''];
}

function sendReportEmailWithSmtp(array $recipients, string $subject, string $htmlContent, string $textContent): void
{
    if (!class_exists(PHPMailer::class)) {
        throw new RuntimeException('phpmailer/phpmailer is required. Run composer install for this function package.');
    }

    $host = trim((string)(getenv('MAIL_HOST') ?: 'smtp-relay.brevo.com'));
    $port = (int)(getenv('MAIL_PORT') ?: 587);
    $username = trim((string)(getenv('MAIL_USERNAME') ?: '8f76de001@smtp-brevo.com'));
    $password = (string)(getenv('MAIL_PASSWORD') ?: 'bskefLpgWbPzmjd');
    $encryption = strtolower(trim((string)(getenv('MAIL_ENCRYPTION') ?: 'tls')));
    $fromEmail = trim((string)(getenv('MAIL_FROM_ADDRESS') ?: getenv('BREVO_SENDER_EMAIL') ?: 'pyaesonephyo@official-crystal.com'));
    $fromName = trim((string)(getenv('MAIL_FROM_NAME') ?: getenv('BREVO_SENDER_NAME') ?: 'Report Service'));

    if ($host === '' || $username === '' || $password === '' || $fromEmail === '') {
        throw new RuntimeException('SMTP environment variables are not fully configured.');
    }

    try {
        $mailer = new PHPMailer(true);
        $mailer->isSMTP();
        $mailer->Host = $host;
        $mailer->Port = $port;
        $mailer->SMTPAuth = true;
        $mailer->Username = $username;
        $mailer->Password = $password;
        $mailer->CharSet = 'UTF-8';

        if ($encryption === 'tls') {
            $mailer->SMTPSecure = PHPMailer::ENCRYPTION_STARTTLS;
        } elseif ($encryption === 'ssl') {
            $mailer->SMTPSecure = PHPMailer::ENCRYPTION_SMTPS;
        } elseif ($encryption !== '' && $encryption !== 'null' && $encryption !== 'none') {
            throw new RuntimeException("Unsupported MAIL_ENCRYPTION value [{$encryption}].");
        }

        if (filter_var((string)(getenv('MAIL_SMTP_DEBUG') ?: ''), FILTER_VALIDATE_BOOLEAN)) {
            $mailer->SMTPDebug = SMTP::DEBUG_SERVER;
        }

        $mailer->setFrom($fromEmail, $fromName);

        foreach ($recipients as $email) {
            $mailer->addAddress($email);
        }

        $mailer->isHTML(true);
        $mailer->Subject = $subject;
        $mailer->Body = $htmlContent;
        $mailer->AltBody = $textContent;

        $mailer->send();
    } catch (PHPMailerException $e) {
        throw new RuntimeException('SMTP mail request failed: ' . $e->getMessage(), 0, $e);
    }
}
