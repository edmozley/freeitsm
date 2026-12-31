<?php
/**
 * Public CSAT survey landing page.
 *
 * NO authentication — the URL itself is the credential. The token is matched
 * against ticket_csat_responses.token; an invalid or already-responded token
 * shows a friendly error rather than leaking which is which (timing-safe).
 */
require_once __DIR__ . '/../../config.php';
require_once __DIR__ . '/../../includes/functions.php';
require_once __DIR__ . '/../../includes/csat.php';
require_once __DIR__ . '/../../includes/i18n_guarded.php';

// No session here at all - the locale comes from Accept-Language, so a
// customer reads the survey in their own language without an account.
i18nGuardedInit('tickets.csat.survey');

$token = isset($_GET['token']) ? trim($_GET['token']) : '';
$conn  = connectToDatabase();

// Read survey scale setting before any branch — it's needed by both POST and GET
$scaleMode = csatGetSetting($conn, 'csat_scale', 'stars');

$response = null;
$ticket   = null;
$error    = '';

// GH #217: CSAT switched off for the install - a neutral page, no lookup, nothing saved.
if (!moduleIsEnabled($conn, 'csat')) {
    $error = 'off';
} elseif ($token === '' || !preg_match('/^[a-f0-9]{20,64}$/i', $token)) {
    $error = 'invalid';
} else {
    // Stored as a hash (includes/csat.php csatTokenWhere()); older plain rows still match.
    [$tokWhere, $tokParams] = csatTokenWhere($conn, $token);
    $stmt = $conn->prepare(
        "SELECT cr.id, cr.ticket_id, cr.responded_datetime, cr.sent_datetime,
                t.ticket_number, t.subject,
                COALESCE(u.preferred_name, u.display_name, u.email) AS requester_name
         FROM ticket_csat_responses cr
         INNER JOIN tickets t ON t.id = cr.ticket_id
         LEFT JOIN users u ON u.id = t.user_id
         WHERE $tokWhere"
    );
    $stmt->execute($tokParams);
    $response = $stmt->fetch(PDO::FETCH_ASSOC);
    $linkDays = csatLinkDays($conn);
    if (!$response) {
        $error = 'invalid';
    } elseif ($response['responded_datetime']) {
        $error = 'already';
    } elseif ($linkDays > 0 && !empty($response['sent_datetime'])
              && strtotime($response['sent_datetime'] . ' UTC') < time() - $linkDays * 86400) {
        $error = 'expired';   // Tickets -> Settings -> CSAT: links stop working after N days
    } else {
        $ticket = [
            'number'  => $response['ticket_number'],
            'subject' => $response['subject'],
            'name'    => $response['requester_name'],
        ];
    }
}

$showThanks = false;

if ($_SERVER['REQUEST_METHOD'] === 'POST' && !$error) {
    $rating  = (int)($_POST['rating'] ?? 0);
    $comment = trim($_POST['comment'] ?? '');
    if ($rating < 1 || $rating > 5) {
        $error = 'invalid_rating';
    } else {
        try {
            $upd = $conn->prepare(
                "UPDATE ticket_csat_responses
                 SET rating = ?, comment = ?, responded_datetime = UTC_TIMESTAMP()
                 WHERE id = ? AND responded_datetime IS NULL"
            );
            $upd->execute([$rating, $comment !== '' ? $comment : null, (int)$response['id']]);
            $showThanks = true;
        } catch (Exception $e) {
            error_log('csat.php: ' . $e->getMessage());
            $error = 'server';
        }
    }
}

// Picked when emoji scale; renders the same 1-5 score visually
$emojis = ['', '😡', '🙁', '😐', '🙂', '😀'];
?>
<!DOCTYPE html>
<html lang="<?= trLocale() ?>">
<head>
    <link rel="icon" type="image/svg+xml" href="<?php echo defined('BASE_URL') ? BASE_URL : '/'; ?>favicon.svg">
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title><?= trh('title', 'How did we do?') ?></title>
<style>
* { margin: 0; padding: 0; box-sizing: border-box; }
body {
    font-family: 'Segoe UI', Tahoma, Geneva, Verdana, sans-serif;
    background: linear-gradient(135deg, #667eea 0%, #764ba2 100%);
    min-height: 100vh;
    display: flex;
    align-items: center;
    justify-content: center;
    padding: var(--space-5, 20px);
    color: #333;
}
.card {
    background: white;
    max-width: 520px;
    width: 100%;
    border-radius: 14px;
    box-shadow: 0 12px 50px rgba(0,0,0,0.25);
    padding: 40px 36px;
    text-align: center;
}
h1 { font-size: var(--font-size-4xl, 24px); margin-bottom: var(--space-2, 8px); }
p.ticket { font-size: var(--font-size-lg, 14px); color: #666; margin-bottom: 28px; }
p.intro { font-size: var(--font-size-xl, 16px); line-height: 1.5; margin-bottom: 26px; color: #444; }

/* Stars: classic fill-on-hover with trailing effect (hover #3 fills #1+#2+#3).
   Emojis: single-highlight greyscale-to-colour, because "all previous emojis
   also light up" doesn't make conceptual sense the way it does for stars. */
.rating {
    display: flex;
    justify-content: center;
    gap: 6px;
    margin: var(--space-6, 24px) 0 var(--space-3, 12px);
}
.rating-item {
    cursor: pointer;
    user-select: none;
    transition: transform 0.12s ease;
    line-height: 1;
    display: inline-flex;
    align-items: center;
    justify-content: center;
}
.rating-item:hover { transform: scale(1.15); }

/* ---- Stars ---- */
.rating.stars .star-icon {
    width: 46px;
    height: 46px;
    color: #d4d4d8;       /* unfilled — pale grey outline */
    fill: white;          /* hollow centre */
    stroke: currentColor;
    stroke-width: 1.5;
    transition: color 0.12s ease, fill 0.12s ease;
}
.rating.stars .rating-item.active .star-icon,
.rating.stars .rating-item.hover-active .star-icon {
    color: #f59e0b;       /* gold border on fill */
    fill: #fbbf24;        /* gold inside */
}

/* ---- Emojis ---- */
.rating.emojis .rating-item {
    font-size: 44px;
    filter: grayscale(1) opacity(0.4);
    transition: filter 0.12s ease, transform 0.12s ease;
}
.rating.emojis .rating-item:hover,
.rating.emojis .rating-item.active {
    filter: none;
    transform: scale(1.25);
}

.rating-caption {
    font-size: var(--font-size-md, 13px);
    color: #666;
    min-height: 1.4em;
    margin-bottom: 22px;
    transition: color 0.12s ease;
}
.rating-caption.locked { color: #333; font-weight: 600; }

textarea {
    width: 100%;
    border: 1px solid #ddd;
    border-radius: var(--radius-md, 6px);
    padding: 10px var(--space-3, 12px);
    font-family: inherit;
    font-size: var(--font-size-lg, 14px);
    min-height: 80px;
    resize: vertical;
    margin-bottom: var(--space-5, 20px);
}
textarea:focus { outline: none; border-color: #667eea; }
button.submit {
    background: linear-gradient(135deg, #667eea 0%, #764ba2 100%);
    color: white;
    border: none;
    padding: var(--space-3, 12px) 36px;
    border-radius: var(--radius-md, 6px);
    font-size: var(--font-size-xl, 16px);
    font-weight: 600;
    cursor: pointer;
    transition: transform 0.15s;
}
button.submit:hover { transform: translateY(-2px); }
button.submit:disabled { opacity: 0.5; cursor: not-allowed; transform: none; }

.thanks-icon { font-size: 56px; margin-bottom: var(--space-3, 12px); }
.error-box {
    background: #fee;
    color: #c33;
    border-left: 4px solid #c33;
    padding: 14px var(--space-4, 16px);
    border-radius: var(--radius-md, 6px);
    margin: var(--space-5, 20px) 0;
    text-align: left;
    font-size: var(--font-size-lg, 14px);
}
</style>
    <link rel="stylesheet" href="../../assets/css/mobile.css?v=222">
</head>
<body data-mobile-page="csat-survey">
<div class="card">

<?php if ($showThanks): ?>
    <div class="thanks-icon">✅</div>
    <h1><?= trh('thanks_heading', 'Thanks for your feedback!') ?></h1>
    <p class="intro"><?= trh('thanks_body', 'We’ve recorded your response. The team will use it to keep improving the service.') ?></p>

<?php elseif ($error === 'off'): /* GH #217 */ ?>
    <h1><?= trh('off_heading', 'We’re no longer collecting feedback') ?></h1>
    <p class="intro"><?= trh('off_body', 'Thank you.') ?></p>

<?php elseif ($error === 'invalid'): ?>
    <h1><?= trh('invalid_heading', 'This survey link isn’t valid') ?></h1>
    <p class="intro"><?= trh('invalid_body', 'The link may have been mistyped, or it’s already been used. If you believe this is a mistake, please reply to the original ticket email.') ?></p>

<?php elseif ($error === 'expired'): ?>
    <h1><?= trh('expired_heading', 'This survey link has expired') ?></h1>
    <p class="intro"><?= trh('expired_body', 'Survey links only work for a while after they are sent. Thank you all the same - if there is something we should know, please reply to the original ticket email.') ?></p>

<?php elseif ($error === 'already'): ?>
    <h1><?= trh('already_heading', 'You’ve already responded') ?></h1>
    <p class="intro"><?= trh('already_body', 'Thanks — we’ve already got your feedback for this ticket. Each survey link can only be used once.') ?></p>

<?php elseif ($error === 'server'): ?>
    <h1><?= trh('error_heading', 'Something went wrong') ?></h1>
    <p class="intro"><?= trh('error_body', 'We couldn’t save your response just now. Please try again in a minute, or reply to the original ticket email.') ?></p>

<?php else: ?>
    <h1><?= trh('title', 'How did we do?') ?></h1>
    <p class="ticket"><?= trh('ticket_line', 'Ticket') ?> <strong><?= htmlspecialchars($ticket['number']) ?></strong> &middot; <?= htmlspecialchars($ticket['subject']) ?></p>
    <?php $firstName = explode(' ', (string)$ticket['name'])[0]; ?>
    <p class="intro"><?= $firstName !== ''
        ? trh('intro', 'Hi {name}, thanks for letting us help. How would you rate the experience?', ['name' => $firstName])
        : trh('intro_noname', 'Hi, thanks for letting us help. How would you rate the experience?') ?></p>

    <?php if ($error === 'invalid_rating'): ?>
        <div class="error-box"><?= trh('need_rating', 'Please pick a rating before submitting.') ?></div>
    <?php endif; ?>

    <form method="POST">
        <div class="rating <?= $scaleMode === 'emojis' ? 'emojis' : 'stars' ?>" id="rating">
            <?php for ($i = 1; $i <= 5; $i++): ?>
                <div class="rating-item" data-rating="<?= $i ?>">
                    <?php if ($scaleMode === 'emojis'): ?>
                        <?= $emojis[$i] ?>
                    <?php else: ?>
                        <svg class="star-icon" viewBox="0 0 24 24" xmlns="http://www.w3.org/2000/svg">
                            <polygon points="12 2 15.09 8.26 22 9.27 17 14.14 18.18 21.02 12 17.77 5.82 21.02 7 14.14 2 9.27 8.91 8.26 12 2" />
                        </svg>
                    <?php endif; ?>
                </div>
            <?php endfor; ?>
        </div>
        <div class="rating-caption" id="ratingCaption"><?= trh('hint', 'Hover and click to rate') ?></div>

        <input type="hidden" name="rating" id="ratingInput" value="">
        <textarea name="comment" placeholder="<?= trh('comment_ph', "Anything you'd like to add? (optional)") ?>" maxlength="2000"></textarea>
        <button type="submit" class="submit" id="submitBtn" disabled><?= trh('submit', 'Submit feedback') ?></button>
    </form>

    <script>
    (function () {
        const scale = <?= json_encode($scaleMode) ?>;
        const labels = ['',
            <?= trj('rating_1', 'Very dissatisfied') ?>,
            <?= trj('rating_2', 'Dissatisfied') ?>,
            <?= trj('rating_3', 'Neutral') ?>,
            <?= trj('rating_4', 'Satisfied') ?>,
            <?= trj('rating_5', 'Very satisfied') ?>];
        // "4 / 5 - Satisfied". A template, not concatenation: the number does
        // not lead the sentence in every language.
        const captionTpl = <?= trj('caption', '{n} / 5 — {label}') ?>;
        const hintText   = <?= trj('hint', 'Hover and click to rate') ?>;
        const items = Array.from(document.querySelectorAll('.rating-item'));
        const caption = document.getElementById('ratingCaption');
        const input = document.getElementById('ratingInput');
        const submit = document.getElementById('submitBtn');
        let locked = null; // the clicked rating, or null if not yet picked

        function captionFor(n) {
            return captionTpl.replace('{n}', n).replace('{label}', labels[n]);
        }

        // Hover preview: stars fill trailing (1..n highlight), emojis only the hovered one
        function applyHover(n) {
            items.forEach(el => {
                const r = parseInt(el.dataset.rating, 10);
                if (scale === 'stars') {
                    el.classList.toggle('hover-active', n !== null && r <= n);
                }
                // emojis use the :hover pseudo + .active class; no extra work here
            });
            caption.classList.remove('locked');
            caption.textContent = n !== null ? captionFor(n) : (locked !== null ? captionFor(locked) : hintText);
            if (locked !== null && n === null) caption.classList.add('locked');
        }

        function applyLocked(n) {
            locked = n;
            input.value = n;
            submit.disabled = false;
            items.forEach(el => {
                const r = parseInt(el.dataset.rating, 10);
                if (scale === 'stars') {
                    el.classList.toggle('active', r <= n);
                    el.classList.remove('hover-active');
                } else {
                    el.classList.toggle('active', r === n);
                }
            });
            caption.textContent = captionFor(n);
            caption.classList.add('locked');
        }

        items.forEach(el => {
            const r = parseInt(el.dataset.rating, 10);
            el.addEventListener('mouseenter', () => applyHover(r));
            el.addEventListener('click',      () => applyLocked(r));
        });
        document.getElementById('rating').addEventListener('mouseleave', () => applyHover(null));
    })();
    </script>
<?php endif; ?>

</div>
    <script src="../../assets/js/mobile.js?v=106"></script>
</body>
</html>
