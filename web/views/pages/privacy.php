<div class="container py-5" style="max-width:820px">
  <a class="d-flex align-items-center gap-2 fw-bold mb-4" href="<?= url('/') ?>"><span class="brand-logo" style="background:#1d4ed8;color:#fff">AK</span>AK DataHub</a>
  <h1 class="h3 fw-bold">Privacy Policy — AK DataHub &amp; AK DataHub Chrome Extension</h1>
  <p class="text-muted">Last updated <?= e(date('j F Y', filemtime(__FILE__))) ?>. Operator: AKDWK (akdwk.in).</p>
  <h2 class="h5 mt-4">What the Chrome extension accesses</h2>
  <ul>
    <li><strong>Your AK DataHub sign-in.</strong> Your email and password are sent once, over HTTPS, to your AK DataHub server to sign in. The password is never stored by the extension. The extension stores a session token (refreshed automatically) and a random installation ID in Chrome's local extension storage.</li>
    <li><strong>The address of the active tab — only when you click the extension.</strong> If it is a Google Maps search, the extension extracts the search words and map coordinates from the URL to pre-fill the job form. You review and confirm them before anything is sent.</li>
    <li><strong>Nothing else.</strong> The extension does not read the content of web pages, does not run scripts in pages, does not read other tabs, browsing history, cookies or network traffic, and does not collect personal information.</li>
  </ul>
  <h2 class="h5 mt-4">What is sent to AK DataHub</h2>
  <p>Only what you confirm when you start an extraction: keyword, location, category, record limit, mode and the Google Maps URL (host, path and query) with its coordinates; plus your browser/OS name and version, extension version and technical event logs (no page content, no personal data, no tokens). Data is sent only to the AK DataHub server you configure (by default <code>datahub.akdwk.in</code>).</p>
  <h2 class="h5 mt-4">Where business data comes from</h2>
  <p>Business records are produced by the AK DataHub server, not by the extension: simulated, clearly labelled <strong>DEMO</strong> records in Testing Mode, or — only when an administrator enables it — the official Google Places API, used according to Google's terms. The extension never uploads business records.</p>
  <h2 class="h5 mt-4">Retention, sharing and control</h2>
  <p>Data is stored in your organisation's AK DataHub database and is not sold or shared with third parties. Administrators can revoke an installation at any time; uninstalling the extension deletes its local data. Signing out ends the session on the server. Extension logs are kept for 90 days.</p>
  <h2 class="h5 mt-4">Contact</h2>
  <p>AKDWK — <a href="https://akdwk.in">akdwk.in</a></p>
</div>
