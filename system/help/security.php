<?php
/**
 * System Help — Security.
 */
require __DIR__ . '/_init.php';
$helpSlug = 'security';
require __DIR__ . '/_top.php';
?>

<!-- 1. Overview -->
<div class="help-section" id="overview">
    <div class="help-section-header"><?php echo helpSectionNum('overview'); ?>
        <div>
            <h3>What this page controls</h3>
            <p>System &rarr; Security is where you tune the defences around the local username-and-password login. Each card is a separate guard rail; set the ones you want, leave the rest at their defaults, and press <strong>Save</strong>.</p>
        </div>
    </div>
    <p>These are the guard rails, each covered below:</p>
    <div class="help-cards">
        <div class="help-card">
            <h4>Portal sign-up</h4>
            <p>Whether people can create their own portal account, and who is let straight in.</p>
        </div>
        <div class="help-card">
            <h4>Trusted device</h4>
            <p>How long a remembered device can skip the one-time code after a successful sign-in.</p>
        </div>
        <div class="help-card">
            <h4>Keep me signed in</h4>
            <p>Let analysts stay signed in on a browser for a set number of days.</p>
        </div>
        <div class="help-card">
            <h4>Password expiry</h4>
            <p>Force people to set a new password after a set number of days.</p>
        </div>
        <div class="help-card">
            <h4>Account lockout</h4>
            <p>Lock a single account after too many failed attempts, for a cooling-off period.</p>
        </div>
        <div class="help-card">
            <h4>IP ban</h4>
            <p>Block an attacking IP address that is spraying attempts across many accounts.</p>
        </div>
    </div>
    <div class="help-note"><strong>Most fields treat <code>0</code> as &ldquo;off&rdquo;.</strong> A duration or count of zero disables that particular control, so you can switch features on one at a time. All values save together when you press <strong>Save</strong>.</div>
    <div class="help-note"><strong>Identity-provider users are unaffected.</strong> These rules apply to local passwords only. If someone signs in via SSO, their provider enforces lockout, MFA and password rules — see System &rarr; Single Sign-On.</div>
</div>

<!-- Portal sign-up (5.12.0) - includes/portal_registration.php -->
<div class="help-section" id="selfreg">
    <div class="help-section-header"><?php echo helpSectionNum('selfreg'); ?>
        <div>
            <h3>Portal sign-up</h3>
            <p>With <strong>Allow self-registration</strong> on, anybody can open the self-service portal's sign-in page and create an account - and an account can see the portal's knowledge articles and forms. These settings decide who is let straight in. Every sign-up is still confirmed by an email link before any password is set.</p>
        </div>
    </div>
    <div class="help-table"><table>
        <tr><th>Setting</th><th>What it does</th></tr>
        <tr><td><strong>Approved domains</strong></td><td>Addresses at these domains are let in as soon as they confirm. One per line, for example <code>example.com</code>.</td></tr>
        <tr><td><strong>Also approve companies' own domains</strong></td><td>On by default. The domains registered on each company count as approved, and the person is filed under that company. Free email domains such as gmail.com never count this way - list one above by name if you really mean it.</td></tr>
        <tr><td><strong>Anyone else</strong></td><td><em>Waits for approval</em> (the default): the account is made once they confirm, but cannot sign in until an administrator approves it. <em>Is refused</em>: they are told an account cannot be made, and no email is sent.</td></tr>
    </table></div>
    <ul>
        <li><strong>People you already know are never held.</strong> Somebody with an existing account that has a company - from an earlier email, or one you created - is let in whatever their domain. On a single-company install every account has the company, so the rule applies to new addresses only.</li>
        <li><strong>"Forgot your password?" follows the same rule.</strong> Setting a <em>first</em> password on an account with no company - which anybody who has ever emailed you has - waits for approval too, so the reset link is not a way round it.</li>
        <li><strong>Portal sign-ups</strong>, the card below the settings, lists who is waiting, with <strong>Approve</strong> and <strong>Decline</strong>. On a multi-company install you can choose the company as you approve, which decides the knowledge and forms they see. Administrators also get a bell when somebody starts waiting.</li>
        <li><strong>The record</strong> under it shows every sign-up: who, which address, their IP address and browser, and what happened - let in, held, refused, or stopped for making too many attempts.</li>
        <li><strong>Limits:</strong> one IP address may try 10 times an hour, and one email address 3 times an hour; after that they wait an hour. Password-reset requests have the same limits, and say nothing different when a limit is reached.</li>
    </ul>
    <div class="help-note"><strong>Upgrading with sign-up already on?</strong> Until 5.12.0 anybody could sign up. Now anybody from a domain you have not approved waits for you. Add your own domains to <strong>Approved domains</strong> (or register them on your companies) and only strangers will wait.</div>
</div>

<!-- 2. Trusted device -->
<div class="help-section" id="trusted">
    <div class="help-section-header"><?php echo helpSectionNum('trusted'); ?>
        <div>
            <h3>Trusted device</h3>
            <p>After a successful sign-in with a one-time code, a device can be remembered so the person isn't asked for the <strong>code</strong> again for a while. This setting controls how long that trust lasts. They still type their password whenever they sign in - to stay signed in, see <a href="#keep">Keep me signed in</a>.</p>
        </div>
    </div>
    <div class="help-table"><table>
        <tr><th>Setting</th><th>What it does</th></tr>
        <tr><td><strong>Trust duration</strong></td><td>The number of days a remembered device stays trusted before the person is challenged again. Range 0&ndash;365.</td></tr>
    </table></div>
    <p>Set it to <code>0</code> to never trust a device — every sign-in is treated fresh. A higher number is more convenient but means a lost or shared machine stays trusted for longer.</p>
    <div class="help-note"><strong>Choosing a value:</strong> 30 days suits most internal staff. For higher-sensitivity desks, keep it short (7 days or less), or <code>0</code> to disable trusted devices entirely.</div>
</div>

<!-- Keep me signed in (GH #443) -->
<div class="help-section" id="keep">
    <div class="help-section-header"><?php echo helpSectionNum('keep'); ?>
        <div>
            <h3>Keep me signed in</h3>
            <p>Without it, a sign-in lasts only as long as the browser session: about 24 minutes of no activity, closing the browser, or restarting the server (or the Docker container) means signing in again. With it, analysts can tick <strong>Keep me signed in</strong> on the sign-in page and stay signed in on that browser for the period you choose.</p>
        </div>
    </div>
    <div class="help-table"><table>
        <tr><th>Setting</th><th>What it does</th></tr>
        <tr><td><strong>Keep analysts signed in</strong></td><td><em>Off</em> (the default: no tick on the sign-in page), or 1, 7, 14 or 30 days. Shortening it applies to browsers already kept signed in.</td></tr>
    </table></div>
    <ul>
        <li><strong>It ends</strong> when the period is up, when they sign out, when their password changes (by them or an administrator), when they are deactivated or locked, and when you turn this off.</li>
        <li><strong>Two-factor:</strong> they type the code once, when they tick the box. After that, the browser counts as having passed it.</li>
        <li><strong>Avatar menu &rarr; Signed-in devices</strong> lists every browser an analyst is signed in on - kept signed in or not - with its IP address, when it signed in and when it was last active. <strong>Sign out</strong> on any of them, or <strong>Sign out of all other devices</strong>, takes effect at that browser's next click and ends its Keep me signed in too. Analysts can only ever sign out their own devices; an administrator can sign out anyone's from <strong>System &rarr; Analysts &rarr; edit &rarr; Signed-in devices</strong>, including <strong>Sign out everywhere</strong>.</li>
        <li>A copied cookie that is used after the owner's is spotted, and every browser of that analyst is signed out.</li>
        <li><strong>Tabs the browser brings back</strong> when it starts (Brave, or Chrome's <em>Continue where you left off</em>) keep working: the first time such a page saves something, it picks up the new session's security token by itself, so nobody has to reload it.</li>
    </ul>
    <div class="help-note"><strong>Choosing a value:</strong> 14 days suits most desks where each analyst has their own computer. On shared or public computers, analysts should simply not tick it. Not for single sign-on (the identity provider decides how long that lasts) or the self-service portal.</div>
</div>

<!-- 3. Password expiry -->
<div class="help-section" id="password">
    <div class="help-section-header"><?php echo helpSectionNum('password'); ?>
        <div>
            <h3>Password expiry</h3>
            <p>Require people to change their local password periodically. When a password reaches this age, the person is prompted to set a new one at their next sign-in.</p>
        </div>
    </div>
    <div class="help-table"><table>
        <tr><th>Setting</th><th>What it does</th></tr>
        <tr><td><strong>Password expiry</strong></td><td>The maximum age, in days, of a local password before a change is forced. Range 0&ndash;365.</td></tr>
    </table></div>
    <p>Set it to <code>0</code> to never expire passwords.</p>
    <div class="help-note"><strong>Choosing a value:</strong> modern guidance (e.g. NCSC) discourages frequent forced rotation, because it pushes people toward weaker, predictable passwords. If you must rotate, 90 days is a common compromise; otherwise leave it at <code>0</code> and rely on strong, unique passwords plus the lockout controls below.</div>
</div>

<!-- 4. Account lockout -->
<div class="help-section" id="lockout">
    <div class="help-section-header"><?php echo helpSectionNum('lockout'); ?>
        <div>
            <h3>Account lockout</h3>
            <p>Lock a single account after repeated failed sign-ins, then release it automatically after a cooling-off period. This blunts password-guessing against one person. It applies to the analyst sign-in and the self-service portal's sign-in alike (each counts its own accounts); on the portal an address nobody has is locked the same way, so the lock gives away nothing about which accounts exist.</p>
        </div>
    </div>
    <div class="help-table"><table>
        <tr><th>Setting</th><th>What it does</th></tr>
        <tr><td><strong>Maximum failed attempts</strong></td><td>How many failed sign-ins are allowed before the account is locked. Range 0&ndash;20. Set to <code>0</code> to disable account lockout.</td></tr>
        <tr><td><strong>Lockout duration</strong></td><td>How long, in minutes, the account stays locked once the limit is hit. Range 1&ndash;1440 (up to 24 hours).</td></tr>
    </table></div>
    <p>When the duration elapses the account unlocks itself — no admin action needed.</p>
    <div class="help-note"><strong>Choosing values:</strong> 5 attempts with a 15&ndash;30 minute lockout stops automated guessing while leaving room for genuine typos. Avoid very low limits (1&ndash;2), which lock people out on honest mistakes, and very long durations that turn into support tickets.</div>
</div>

<!-- 5. IP ban -->
<div class="help-section" id="ipban">
    <div class="help-section-header"><?php echo helpSectionNum('ipban'); ?>
        <div>
            <h3>IP ban</h3>
            <p>Account lockout protects one account; an IP ban protects against an attacker who tries account after account from the same address. An address that keeps trying accounts that do not exist, or locked ones, is banned for 24 hours. The analyst sign-in and the portal sign-in each keep their own count, so a ban on one does not stop that address reaching the other. Addresses banned right now are listed on <a href="security-overview.php#bans">System &rarr; Security overview</a>.</p>
        </div>
    </div>
    <div class="help-table"><table>
        <tr><th>Setting</th><th>What it does</th></tr>
        <tr><td><strong>First ban threshold</strong></td><td>How many attempts at unknown or locked accounts from one address trigger its first ban. Range 0&ndash;20. Set to <code>0</code> to disable IP banning.</td></tr>
        <tr><td><strong>Minimum threshold</strong></td><td>After each ban the threshold drops by one, so a repeat offender is banned sooner - but never below this number.</td></tr>
    </table></div>
    <div class="help-note"><strong>How they work together:</strong> with a first ban threshold of <code>5</code> and a minimum of <code>2</code>, the first ban comes after 5 attempts, the second after 4, then 3, then 2 - and every ban after that at 2. A wrong password for a real, unlocked account is not counted here: that is what account lockout is for.</div>
    <div class="help-note warn"><strong>Mind shared addresses.</strong> A whole office often shares one outbound IP. Keep the minimum-accounts value at 2 or more so normal mistakes from behind a single NAT don't ban everyone at once.</div>
    <div class="help-note ok"><strong>Done.</strong> Set what you need, leave the rest at <code>0</code>, and press <strong>Save</strong> — changes take effect immediately for new sign-in attempts.</div>
</div>

<div class="help-section" id="attachments">
    <div class="help-section-header"><?php echo helpSectionNum('attachments'); ?>
        <div>
            <h3>Attachments</h3>
            <p>Which files FreeITSM accepts, and how big they may be - for email, the self-service portal, chat channels, replies and attached documents alike.</p>
        </div>
    </div>
    <ul class="help-list">
        <li><strong>When a file type is not accepted</strong> - keep it, but only as a download that never opens in the browser; or do not keep it. Either way the ticket says what happened.</li>
        <li><strong>Accepted file types</strong> - leave empty for everything FreeITSM considers safe, or list only the extensions you want. You can only narrow the list.</li>
        <li><strong>Largest attachment</strong> - no single attachment can be bigger than this, wherever it arrives. 10 MB unless you change it.</li>
        <li><strong>Largest email</strong> - all the attachments on one inbound email together. 0 means no limit beyond the one above.</li>
    </ul>
    <div class="help-note warn"><strong>PHP has limits of its own.</strong> A file uploaded through the browser (a reply, the portal) is refused by PHP before FreeITSM sees it if it is over <code>upload_max_filesize</code> or <code>post_max_size</code> in php.ini, and a web server or proxy in front can have a lower limit again (nginx <code>client_max_body_size</code>, IIS <code>maxAllowedContentLength</code>). The card shows what PHP on your server accepts and warns when your limit is higher. Email is not uploaded, so it is not held back by those - but it is processed in memory, so a very large email needs PHP's <code>memory_limit</code> to match.</div>
    <p>What an inbound email over these limits does - keep it without the attachments that are too big, or reject it, and who is told - is set in <strong>Tickets &rarr; Settings &rarr; Mailboxes</strong>, where each mailbox can also set limits of its own.</p>
</div>

<?php require __DIR__ . '/_bottom.php'; ?>
