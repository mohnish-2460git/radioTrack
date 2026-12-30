<?php
require_once __DIR__ . '/includes/auth.php';   // public page: no require_login()

date_default_timezone_set('Asia/Kuala_Lumpur');   // tip: move this line into includes/auth.php

/**
 * PRIVACY SWITCH. A celebrity may not want their appearance announced before the show.
 * false = visitors only see the date and time of the next episode (guest stays secret).
 * true  = the guest's name and achievement are shown too. Set this only with the guest's agreement.
 */
const SHOW_NEXT_GUEST_NAME = false;

/** Site artwork in assets/images/. Tries jpg, png, webp then svg, so adding a real photo replaces the placeholder. */
function site_image(string $name): string
{
    foreach (['jpg', 'jpeg', 'png', 'webp', 'svg'] as $ext) {
        if (is_file(__DIR__ . "/assets/images/{$name}.{$ext}")) {
            return BASE_URL . "/assets/images/{$name}.{$ext}";
        }
    }
    return '';
}

/**
 * A photo uploaded through the admin pages. Only uploads/photos/ is ever looked at
 * (basename() blocks "../" tricks), and a placeholder is used when there is no file.
 */
function photo_url(?string $file, string $placeholder): string
{
    $file = basename(trim((string)$file));
    if ($file !== '' && is_file(__DIR__ . '/uploads/photos/' . $file)) {
        return BASE_URL . '/uploads/photos/' . rawurlencode($file);
    }
    return site_image($placeholder);
}

$today = date('Y-m-d');

/* ===================== Data (public columns only, never SELECT *) ===================== */

// Past guests: only people who have actually been interviewed (a completed session)
$pastGuests = [];
try {
    $pastGuests = $pdo->query(
        'SELECT g.guest_id, g.guest_name, g.achievement, g.photo, MAX(i.session_date) AS last_date
         FROM guests g
         JOIN interview_sessions i ON i.guest_id = g.guest_id AND i.status = "completed"
         GROUP BY g.guest_id, g.guest_name, g.achievement, g.photo
         ORDER BY last_date DESC
         LIMIT 6'
    )->fetchAll();
} catch (PDOException $ex) {
    error_log('Home: past guests failed: ' . $ex->getMessage());
}

// Next episode: date and time always, guest details only if the privacy switch allows it
$nextInterview = null;
try {
    $cols = SHOW_NEXT_GUEST_NAME ? 'g.guest_name, g.achievement,' : '';
    $stmt = $pdo->prepare(
        "SELECT {$cols} s.session_date, s.start_time
         FROM interview_sessions s
         JOIN guests g ON g.guest_id = s.guest_id
         WHERE s.status = 'scheduled' AND s.session_date >= ?
         ORDER BY s.session_date ASC, s.start_time ASC
         LIMIT 1"
    );
    $stmt->execute([$today]);
    $nextInterview = $stmt->fetch() ?: null;
} catch (PDOException $ex) {
    error_log('Home: next interview failed: ' . $ex->getMessage());
}

// Active RJs
$rjs = [];
try {
    $rjs = $pdo->query(
        'SELECT full_name, experience_level, years_experience, skills, photo
         FROM staff
         WHERE staff_type = "rj" AND status = "active"
         ORDER BY full_name ASC'
    )->fetchAll();
} catch (PDOException $ex) {
    error_log('Home: RJs failed: ' . $ex->getMessage());
}

// Optional sample audio: the section only appears when the files exist
$audioFile  = is_file(__DIR__ . '/assets/audio/sample.mp3') ? BASE_URL . '/assets/audio/sample.mp3' : '';
$transcript = is_file(__DIR__ . '/assets/audio/sample.txt') ? trim((string)file_get_contents(__DIR__ . '/assets/audio/sample.txt')) : '';

$bodyClass = 'public-home';          // switches on the home page styles in style.css
$pageTitle = 'Weekly Interview Show';
require __DIR__ . '/includes/header.php';
?>

<!-- HERO -->
 <link rel="stylesheet" href="style.css">
<section class="hero" aria-labelledby="hero-heading">
    <div class="hero-grid">
        <div>
            <p class="tagline">Weekly Interview Show</p>
            <h1 id="hero-heading">Voices That Inspire — Live Every Week on radioTrack</h1>
            <p>Tune in for candid conversations with high-profile guests, hosted by our experienced RJs.</p>
        </div>
        <div class="hero-banner">
            <img src="<?= e(site_image('banner')) ?>" alt="Radio studio microphone ready for a live interview" width="1280" height="720">
        </div>
    </div>
</section>

<!-- ABOUT THE SHOW -->
<section aria-labelledby="about-heading">
    <h2 id="about-heading" class="section-title">About the Show</h2>
    <div class="card">
        <p>
            Our weekly interview show brings you face-to-face with high-profile guests from music, film and culture.
            Each episode is hosted by experienced RJs who dig deep into the stories behind the spotlight.
            Join us every week for unfiltered conversations.
        </p>
    </div>
</section>

<!-- NEXT EPISODE -->
<?php if ($nextInterview !== null): ?>
<section aria-labelledby="next-heading">
    <div class="next-interview">
        <div>
            <h2 id="next-heading">Next Episode</h2>
            <?php if (SHOW_NEXT_GUEST_NAME && isset($nextInterview['guest_name'])): ?>
                <p>Upcoming guest: <strong><?= e($nextInterview['guest_name']) ?></strong>, <?= e($nextInterview['achievement']) ?></p>
            <?php else: ?>
                <p>Our next guest will be announced soon. Stay tuned!</p>
            <?php endif; ?>
        </div>
        <div>
            <strong>
                <?= e(date('l, j F Y', strtotime($nextInterview['session_date']))) ?>
                at <?= e(date('g:i A', strtotime($nextInterview['start_time']))) ?>
            </strong>
        </div>
    </div>
</section>
<?php endif; ?>

<!-- LISTEN -->
<?php if ($audioFile !== ''): ?>
<section aria-labelledby="listen-heading">
    <h2 id="listen-heading" class="section-title">Listen</h2>
    <div class="card">
        <p>A short clip from one of our past interviews.</p>
        <audio controls preload="none">
            <source src="<?= e($audioFile) ?>" type="audio/mpeg">
            Your browser does not support audio playback. <a href="<?= e($audioFile) ?>">Download the clip</a>.
        </audio>
        <?php if ($transcript !== ''): ?>
            <details>
                <summary>Read the transcript</summary>
                <p><?= nl2br(e($transcript)) ?></p>
            </details>
        <?php endif; ?>
    </div>
</section>
<?php endif; ?>

<!-- PAST GUESTS -->
<section aria-labelledby="guests-heading">
    <h2 id="guests-heading" class="section-title">Past Guests</h2>

    <?php if ($pastGuests): ?>
        <div class="grid-cards">
            <?php foreach ($pastGuests as $g): ?>
                <article class="guest-card">
                    <img class="card-img" src="<?= e(photo_url($g['photo'], 'guest-placeholder')) ?>"
                         alt="Photo of <?= e($g['guest_name']) ?>" loading="lazy" width="400" height="300">
                    <div class="card-body">
                        <span class="badge">Featured Guest</span>
                        <h3><?= e($g['guest_name']) ?></h3>
                        <?php if ($g['achievement'] !== ''): ?><p><?= e($g['achievement']) ?></p><?php endif; ?>
                    </div>
                </article>
            <?php endforeach; ?>
        </div>
    <?php else: ?>
        <p>Our first guests will appear here after their interviews have aired.</p>
    <?php endif; ?>
</section>

<!-- MEET THE RJs -->
<section aria-labelledby="rjs-heading">
    <h2 id="rjs-heading" class="section-title">Meet the RJs</h2>

    <?php if ($rjs): ?>
        <div class="grid-cards">
            <?php foreach ($rjs as $rj): ?>
                <article class="rj-card">
                    <img class="card-img" src="<?= e(photo_url($rj['photo'], 'rj-placeholder')) ?>"
                         alt="Photo of RJ <?= e($rj['full_name']) ?>" loading="lazy" width="400" height="300">
                    <div class="card-body">
                        <span class="badge"><?= e(ucfirst($rj['experience_level'])) ?> &middot; <?= (int)$rj['years_experience'] ?> yrs experience</span>
                        <h3><?= e($rj['full_name']) ?></h3>
                        <?php if ($rj['skills'] !== ''): ?><p><strong>Skills:</strong> <?= e($rj['skills']) ?></p><?php endif; ?>
                    </div>
                </article>
            <?php endforeach; ?>
        </div>
    <?php else: ?>
        <p>RJ profiles are being updated.</p>
    <?php endif; ?>
</section>

<?php require __DIR__ . '/includes/footer.php'; ?>