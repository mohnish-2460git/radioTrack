<?php
declare(strict_types=1);

require_once __DIR__ . '/includes/conn.php';

if (is_file(__DIR__ . '/includes/functions.php')) {
    require_once __DIR__ . '/includes/functions.php';
}
if (is_file(__DIR__ . '/includes/auth.php')) {
    require_once __DIR__ . '/includes/auth.php';
}

if (!function_exists('e')) {
    function e(?string $value): string
    {
        return htmlspecialchars($value ?? '', ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }
}

if (!function_exists('current_user')) {
    function current_user()
    {
        return $_SESSION['user'] ?? null;
    }
}

if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

/**
 * Resolve image path safely.
 * Checks uploads/photos/ first, then uploads/, then fallback.
 */
function publicImage(?string $path, string $fallback = 'uploads/guest-placeholder.jpg'): string
{
    $path = trim((string)$path);
    if ($path !== '') {
        $candidates = [
            'uploads/photos/' . ltrim($path, '/'),
            'uploads/mc/' . ltrim($path, '/'),
            'uploads/' . ltrim($path, '/'),
            $path,
        ];
        foreach ($candidates as $c) {
            if (is_file(__DIR__ . '/' . ltrim($c, '/'))) {
                return e($c);
            }
        }
    }
    return e($fallback);
}

// 1. Past Guests
$pastGuests = [];
try {
    $sqlGuests = "
        SELECT guest_name, photo, achievement
        FROM guests
        ORDER BY guest_id DESC
        LIMIT 6
    ";
    $pastGuests = $pdo->query($sqlGuests)->fetchAll();
} catch (Throwable $ex) {
    $pastGuests = [];
}

// 2. Next Scheduled Interview
$nextInterview = null;
try {
    $sqlNext = "
        SELECT g.guest_name, g.achievement, s.session_date, s.start_time
        FROM interview_sessions s
        INNER JOIN guests g ON g.guest_id = s.guest_id
        WHERE s.status = 'scheduled'
        ORDER BY s.session_date ASC, s.start_time ASC
        LIMIT 1
    ";
    $nextInterview = $pdo->query($sqlNext)->fetch() ?: null;
} catch (Throwable $ex) {
    $nextInterview = null;
}

// 3. Active RJs
$rjs = [];
try {
    $sqlRjs = "
        SELECT full_name, experience_level, years_experience, skills, photo
        FROM staff
        WHERE staff_type = 'rj'
          AND status = 'active'
        ORDER BY staff_id ASC
    ";
    $rjs = $pdo->query($sqlRjs)->fetchAll();
} catch (Throwable $ex) {
    $rjs = [];
}

$hasHeader = is_file(__DIR__ . '/includes/header.php');
$hasFooter = is_file(__DIR__ . '/includes/footer.php');

if ($hasHeader) {
    $pageTitle = 'radioTrack — Weekly Interview Show';
    require_once __DIR__ . '/includes/header.php';
} else {
    ?>
    <!DOCTYPE html>
    <html lang="en">
    <head>
        <meta charset="UTF-8">
        <meta name="viewport" content="width=device-width, initial-scale=1.0">
        <title>radioTrack — Weekly Interview Show</title>
        <link rel="stylesheet" href="style.css">
    </head>
    <body>
    <header class="site-header">
        <div class="container header-inner">
            <a href="index.php" class="brand">
                <img src="uploads/logo.png" alt="radioTrack station logo">
                <span>radioTrack</span>
            </a>
            <a href="login.php" class="btn">Staff Login</a>
        </div>
    </header>
    <?php
}
?>

<div class="public-home">
<main>
    <!-- HERO -->
    <section class="hero" aria-labelledby="hero-heading">
        <div class="container hero-grid">
            <div>
                <p class="tagline">Weekly Interview Show</p>
                <h1 id="hero-heading">Voices That Inspire — Live Every Week on radioTrack</h1>
                <p style="margin-top: 1rem; color: var(--text-muted); max-width: 55ch;">
                    Tune in for candid conversations with high-profile guests, hosted by our experienced RJs.
                </p>
            </div>
            <div class="hero-banner">
                <img src="<?= publicImage('banner.jpg', 'uploads/banner.jpg') ?>" alt="Radio studio microphone and mixing console during a live interview">
            </div>
        </div>
    </section>

    <!-- ABOUT THE SHOW -->
    <section aria-labelledby="about-heading">
        <div class="container">
            <h2 id="about-heading" class="section-title">About the Show</h2>
            <div class="card">
                <p>
                    Our weekly interview show brings you face-to-face with high-profile guests from music, film, and culture.
                    Each episode is hosted by experienced RJs who dig deep into the stories behind the spotlight.
                    Join us every week for unfiltered conversations and exclusive performances.
                </p>
            </div>
        </div>
    </section>

    <!-- NEXT INTERVIEW -->
    <?php if ($nextInterview !== null): ?>
    <section aria-labelledby="next-heading" style="padding-top: 0;">
        <div class="container">
            <div class="next-interview">
                <div>
                    <h2 id="next-heading" style="font-size: 1.25rem; margin-bottom: 0.25rem;">Next Interview</h2>
                    <p>
                        Upcoming guest: <strong><?= e($nextInterview['guest_name'] ?? '') ?></strong>
                        — <?= e($nextInterview['achievement'] ?? '') ?>
                    </p>
                </div>
                <div>
                    <strong>
                        <?= e(date('l, F j, Y', strtotime((string)($nextInterview['session_date'] ?? 'now')))) ?>
                        at <?= e(date('g:i A', strtotime((string)($nextInterview['start_time'] ?? 'now')))) ?>
                    </strong>
                </div>
            </div>
        </div>
    </section>
    <?php endif; ?>

    <!-- PAST GUESTS -->
    <section aria-labelledby="guests-heading">
        <div class="container">
            <h2 id="guests-heading" class="section-title">Past Guests</h2>

            <?php if (count($pastGuests) > 0): ?>
                <div class="grid-cards">
                    <?php foreach ($pastGuests as $guest): ?>
                        <?php
                        // Hardcode filenames so they match your uploads/photos/ folder
                        $name = trim((string)($guest['guest_name'] ?? ''));
                        $photoFile = $guest['photo'] ?? '';

                        if (strcasecmp($name, 'Nani') === 0) {
                            $photoFile = 'nani.jpg';
                        } elseif (strcasecmp($name, 'AK') === 0) {
                            $photoFile = 'ak.jpg';
                        }
                        ?>
                        <article class="guest-card">
                            <img
                                class="card-img"
                                src="<?= publicImage($photoFile) ?>"
                                alt="Photo of <?= e($name ?: 'Guest') ?>"
                                loading="lazy"
                            >
                            <div class="card-body">
                                <span class="badge">Featured Guest</span>
                                <h3><?= e($name) ?></h3>
                                <p><?= e($guest['achievement'] ?? '') ?></p>
                            </div>
                        </article>
                    <?php endforeach; ?>
                </div>
            <?php else: ?>
                <p style="color: var(--text-muted);">No past guests to display yet.</p>
            <?php endif; ?>
        </div>
    </section>

    <!-- MEET THE RJs -->
    <section aria-labelledby="rjs-heading">
        <div class="container">
            <h2 id="rjs-heading" class="section-title">Meet the RJs</h2>

            <?php if (count($rjs) > 0): ?>
                <div class="grid-cards">
                    <?php foreach ($rjs as $rj): ?>
                        <article class="rj-card">
                            <img
                                class="card-img"
                                src="<?= publicImage($rj['photo'] ?? null, 'uploads/rj-placeholder.jpg') ?>"
                                alt="Photo of RJ <?= e($rj['full_name'] ?? '') ?>"
                                loading="lazy"
                            >
                            <div class="card-body">
                                <span class="badge">
                                    <?= e(ucfirst($rj['experience_level'] ?? 'RJ')) ?> • 
                                    <?= (int)($rj['years_experience'] ?? 0) ?> yrs experience
                                </span>
                                <h3><?= e($rj['full_name'] ?? '') ?></h3>
                                <p><strong>Skills:</strong> <?= e($rj['skills'] ?? '') ?></p>
                            </div>
                        </article>
                    <?php endforeach; ?>
                </div>
            <?php else: ?>
                <p style="color: var(--text-muted);">RJ profiles are currently being updated.</p>
            <?php endif; ?>
        </div>
    </section>
</main>
</div>

<?php
if ($hasFooter) {
    require_once __DIR__ . '/includes/footer.php';
} else {
    ?>
    <footer class="site-footer">
        <div class="container footer-inner">
            <div><strong>radioTrack</strong> — Weekly Interview Show</div>
            <div>Contact: <a href="mailto:hello@radiotrack.local">hello@radiotrack.local</a></div>
            <div>&copy; <?= date('Y') ?> radioTrack. All rights reserved.</div>
        </div>
    </footer>
    </body>
    </html>
    <?php
}