<?php
/**
 * System Help — Docker (HTTPS for the container).
 */
require __DIR__ . '/_init.php';
$helpSlug = 'docker';
require __DIR__ . '/_top.php';
?>
<!-- 1. Overview -->
<div class="help-section" id="overview">
    <div class="help-section-header"><?php echo helpSectionNum('overview'); ?>
        <div>
            <h3>What this area does</h3>
            <p>Out of the box, the Docker image serves FreeITSM over plain HTTP, and browsers mark it <strong>Not secure</strong>. This page makes a certificate for the name people use to reach FreeITSM, such as <code>freeitsm.internal</code>, and tells you exactly what else to do to turn HTTPS on.</p>
        </div>
    </div>
    <p>The card only appears when FreeITSM is running in its Docker image. On any other install, your web server (Apache, IIS or nginx) handles HTTPS, and you set it up there.</p>
    <div class="help-note">If a reverse proxy such as Caddy, Traefik or nginx already sits in front of the container, let it handle HTTPS and ignore this page.</div>
    <div class="help-note">Behind a proxy, FreeITSM records the proxy's address for every request until you name it - see <a href="#proxy">Behind a reverse proxy</a>.</div>
</div>

<!-- 2. Why -->
<div class="help-section" id="why">
    <div class="help-section-header"><?php echo helpSectionNum('why'); ?>
        <div>
            <h3>Why not Let's Encrypt</h3>
        </div>
    </div>
    <p>Free public certificate services such as Let's Encrypt only sign names that exist on the public internet and that you can prove you own. Names like <code>freeitsm.internal</code> are reserved for private networks, so nobody owns them and no public service will sign them.</p>
    <p>So FreeITSM makes its own small <strong>certificate authority</strong>, uses it to sign the certificate, and you install the authority's certificate on your PCs once. After that, browsers trust FreeITSM like any other site.</p>
    <div class="help-note ok">The authority is restricted to the one name and IP you entered. Installing it on your PCs does not let it vouch for any other website, even if somebody got hold of its key.</div>
</div>

<!-- 3. Steps -->
<div class="help-section" id="steps">
    <div class="help-section-header"><?php echo helpSectionNum('steps'); ?>
        <div>
            <h3>Turning HTTPS on</h3>
        </div>
    </div>
    <div class="help-steps">
        <div class="help-step"><div class="help-step-num">1</div><div><strong>Type the name and IP.</strong> The name is what people will type in their browser. The IP is the address of the machine running Docker; if you reached the page by IP, it is already filled in. Press <strong>Generate</strong>.</div></div>
        <div class="help-step"><div class="help-step-num">2</div><div><strong>Point the name at the server.</strong> Add a DNS record on your network's DNS server, or a line in the hosts file on each PC. The page shows the exact record.</div></div>
        <div class="help-step"><div class="help-step-num">3</div><div><strong>Install the authority certificate on every PC.</strong> Press <strong>Download</strong> and follow the steps for Windows, Group Policy, Intune or Mac.</div></div>
        <div class="help-step"><div class="help-step-num">4</div><div><strong>Restart the container</strong> with <code>docker compose restart</code> in the folder that holds your <code>docker-compose.yml</code>. The page turns green once the container is using the certificate.</div></div>
        <div class="help-step"><div class="help-step-num">5</div><div><strong>Open FreeITSM over HTTPS.</strong> The standard <code>docker-compose.yml</code> publishes HTTPS on port 8443, so the address is <code>https://freeitsm.internal:8443/</code>. Change the port line to <code>"443:443"</code> to drop the <code>:8443</code>, if nothing else on the machine uses port 443.</div></div>
    </div>
    <div class="help-note warn"><strong>Installed before this page existed?</strong> If your <code>docker-compose.yml</code> has no <code>tls</code> volume, the page asks you to add a small <code>docker-compose.override.yml</code> first and run <code>docker compose up -d</code>. Without it, the next update would delete the certificate, and every PC would need a new one.</div>
</div>

<!-- 4. Changes -->
<div class="help-section" id="changes">
    <div class="help-section-header"><?php echo helpSectionNum('changes'); ?>
        <div>
            <h3>Changing the name or IP</h3>
        </div>
    </div>
    <p>Because the authority only covers one name and IP, changing either makes a <strong>new</strong> authority, and every PC needs the new one installed. The page asks you to confirm first.</p>
    <p>Pressing <strong>Generate</strong> again with the same name and IP keeps the existing authority, so the PCs need nothing new. Do this to renew the certificate before it expires (it lasts a little over two years).</p>
</div>

<!-- 5. Proxy -->
<div class="help-section" id="proxy">
    <div class="help-section-header"><?php echo helpSectionNum('proxy'); ?>
        <div>
            <h3>Behind a reverse proxy</h3>
        </div>
    </div>
    <p>When a reverse proxy, load balancer or Cloudflare Tunnel sits in front of the container, every request reaches FreeITSM from the proxy. So Reporting &rarr; Logs, the audit trails and API key allow-lists all see the proxy's address, not the person's.</p>
    <p>To record the real address, name the proxy in <code>docker-compose.yml</code> and run <code>docker compose up -d</code>:</p>
    <pre><code>      - TRUSTED_PROXIES=192.0.2.10</code></pre>
    <ul>
        <li>The address is then read from the <code>X-Forwarded-For</code> header the proxy adds. For a Cloudflare Tunnel, also set <code>TRUSTED_PROXY_HEADER=CF-Connecting-IP</code>.</li>
        <li>Several proxies: separate them with spaces or commas. IPv6 addresses work too.</li>
        <li><code>docker logs</code> says whether it was accepted, and why not if it wasn't. A wrong value is ignored; FreeITSM still starts.</li>
        <li>It works whether the proxy or the container handles HTTPS, and does not need <code>TRUST_PROXY_HTTPS</code>.</li>
        <li>An API key's allowed addresses must then list the real addresses, not the proxy.</li>
    </ul>
    <div class="help-note warn"><strong>List the proxy's own address, nothing wider.</strong> The header is believed only on requests from the addresses you list, because anyone can write it. A range such as <code>10.0.0.0/8</code> or the whole Docker network also trusts every other machine in it, and any of them could then pretend to be any address. <code>docker logs</code> warns about wide ranges.</div>
    <div class="help-note">A container name such as <code>proxy</code> also works, but it is looked up once when FreeITSM starts: restart FreeITSM after the proxy gets a new address, and start the proxy first.</div>
    <p>On other installs, set this up in the web server instead: <code>mod_remoteip</code> on Apache, or the equivalent on IIS or nginx.</p>
</div>

<!-- 6. A test system (GH #632) -->
<div class="help-section" id="testsys">
    <div class="help-section-header"><?php echo helpSectionNum('testsys'); ?>
        <div>
            <h3>A test system</h3>
        </div>
    </div>
    <p>A test copy of FreeITSM, made from a copy of your live database, would email your real customers and staff: receipts, closure notices, reminders. Mark the copy as a test system and it can't. Put this in its <code>docker-compose.override.yml</code> and run <code>docker compose up -d</code>:</p>
    <pre><code>      - FREEITSM_TEST_SYSTEM=1
      - FREEITSM_TEST_MAIL_REDIRECT=it-test@example.com
      - FREEITSM_TEST_MAIL_ALLOW=alex@example.com,@test.example.com</code></pre>
    <ul>
        <li><strong>FREEITSM_TEST_SYSTEM</strong> - this is a test system. Every email's subject starts <code>[TEST]</code>, and a notice at the bottom of every page says where email goes.</li>
        <li><strong>FREEITSM_TEST_MAIL_ALLOW</strong> - who may still get email: addresses, and whole domains written <code>@example.com</code>, separated by commas. A domain means exactly that domain, not its sub-domains.</li>
        <li><strong>FREEITSM_TEST_MAIL_REDIRECT</strong> - one address that gets, instead, every email meant for anyone else, with a note at the top naming who it was for. Leave it out and those emails are not sent at all; each one is written to the PHP error log (<code>docker logs</code>).</li>
        <li><strong>FREEITSM_TEST_MAIL_READ=1</strong> - also check mailboxes for new email. A test system does not, unless you say so: a copy of live holds the live mailboxes' sign-ins, and checking them would take customers' new email out of the live mailbox. Turn it on once the copy's mailboxes point at test mailboxes.</li>
    </ul>
    <p>It covers every email FreeITSM sends, through every kind of mailbox (Microsoft 365, Gmail, IMAP/SMTP) and the Knowledge and Change sharing settings.</p>
    <div class="help-note">The switch lives with the server, not in the database, on purpose: the database of a test system is usually a copy of live, so a setting kept there would arrive set to "off". On an install without Docker, add the same names to <code>db_config.php</code>, for example <code>define('FREEITSM_TEST_SYSTEM', true);</code> and <code>define('FREEITSM_TEST_MAIL_REDIRECT', 'it-test@example.com');</code>.</div>
</div>

<!-- 7. Troubleshooting -->
<div class="help-section" id="trouble">
    <div class="help-section-header"><?php echo helpSectionNum('trouble'); ?>
        <div>
            <h3>Troubleshooting</h3>
        </div>
    </div>
    <ul>
        <li><strong>The HTTPS address does not load at all.</strong> Check that your <code>docker-compose.yml</code> publishes port 443, and that you restarted the container. Plain HTTP keeps working throughout, so you can always get back to this page.</li>
        <li><strong>"This site can't be reached" or the wrong server.</strong> The name is not pointing at the server yet. Check the DNS record or hosts file line.</li>
        <li><strong>"Your connection is not private".</strong> The authority certificate is not installed on that PC, or it went into the wrong store. It must be under <em>Trusted Root Certification Authorities</em>.</li>
        <li><strong>The page says the certificate files do not match.</strong> Press <strong>Generate</strong> to make a fresh pair. The container stays on plain HTTP until you do.</li>
    </ul>
    <div class="help-note">A broken or missing certificate never stops the container starting: it checks the files each time it starts and only turns HTTPS on when they are valid.</div>
</div>
<?php require __DIR__ . '/_bottom.php'; ?>
