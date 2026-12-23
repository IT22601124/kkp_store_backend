<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Privacy Policy — SB Distribution</title>
    <style>
        :root {
            --bg: #f8fafc;
            --card: #ffffff;
            --text: #0f172a;
            --muted: #475569;
            --border: #e2e8f0;
            --accent: #ff751f;
        }
        * { box-sizing: border-box; }
        body {
            margin: 0;
            padding: 24px 16px 56px;
            font-family: -apple-system, BlinkMacSystemFont, "Segoe UI", Roboto, Helvetica, Arial, sans-serif;
            background: var(--bg);
            color: var(--text);
            line-height: 1.65;
        }
        .container {
            max-width: 820px;
            margin: 0 auto;
            background: var(--card);
            border: 1px solid var(--border);
            border-radius: 16px;
            padding: 32px 28px;
            box-shadow: 0 4px 20px rgba(15, 23, 42, 0.05);
        }
        .badge {
            display: inline-block;
            background: rgba(255, 117, 31, 0.12);
            color: var(--accent);
            font-weight: 700;
            font-size: 12px;
            padding: 4px 10px;
            border-radius: 999px;
            letter-spacing: 0.4px;
            text-transform: uppercase;
        }
        h1 {
            margin: 12px 0 6px;
            font-size: 28px;
            line-height: 1.25;
        }
        .meta {
            color: var(--muted);
            font-size: 14px;
            margin-bottom: 24px;
            padding-bottom: 18px;
            border-bottom: 1px solid var(--border);
        }
        h2 {
            margin: 26px 0 10px;
            font-size: 18px;
            color: var(--text);
        }
        p, li {
            font-size: 15px;
            color: var(--muted);
        }
        ul {
            padding-left: 20px;
            margin: 8px 0 14px;
        }
        li { margin-bottom: 6px; }
        strong { color: var(--text); }
        .callout {
            background: #fff7ed;
            border: 1px solid #fed7aa;
            border-radius: 12px;
            padding: 14px 16px;
            margin: 16px 0;
            font-size: 14px;
            color: #9a3412;
        }
        footer {
            margin-top: 32px;
            padding-top: 16px;
            border-top: 1px solid var(--border);
            font-size: 13px;
            color: var(--muted);
        }
    </style>
</head>
<body>
    <main class="container">
        <span class="badge">SB Distribution</span>
        <h1>Privacy Policy</h1>
        <div class="meta">
            <strong>Application:</strong> SB Distribution (Android package: <code>com.kkp_mobile_app.kkp_rep_mobile_app</code>)<br>
            <strong>Operator:</strong> Sundaram Brothers<br>
            <strong>Last Updated:</strong> December 20, 2026
        </div>

        <p>
            This Privacy Policy explains how <strong>Sundaram Brothers</strong> ("we", "our", or "us") collects, uses,
            stores, and protects information when authorized sales representatives use the <strong>SB Distribution</strong>
            mobile application ("App").
        </p>

        <h2>1. Information We Collect</h2>
        <p>The App is an enterprise field-sales and distribution management tool. We collect only the information required to operate field sales, inventory, and settlement workflows:</p>
        <ul>
            <li><strong>Account &amp; Profile Data:</strong> Representative name, phone number, rep code, assigned branch/route, and optional profile photo. Accounts are created and managed by authorized company administrators.</li>
            <li><strong>Location Data (Foreground Only):</strong> Approximate and precise GPS coordinates (<code>ACCESS_COARSE_LOCATION</code>, <code>ACCESS_FINE_LOCATION</code>) are accessed only while you actively use the App to pin retail outlet coordinates on the map, show proximity to outlets, and open map directions. We do <strong>not</strong> track location in the background.</li>
            <li><strong>Camera &amp; Photos:</strong> Accessed only when you choose to capture or select an image to upload bank transfer/deposit slips or update your profile picture.</li>
            <li><strong>Business &amp; Operational Records:</strong> Retail outlet profiles (shop name, owner name, phone, address, GPS location), sales invoices, payment records, credit limit requests, stock requisitions, cash-to-bank deposits, and daily settlement sheets.</li>
            <li><strong>Device &amp; Notification Data:</strong> Firebase Cloud Messaging (FCM) device registration token used strictly to deliver operational push notifications (such as stock approvals, settlement status updates, and administrative announcements).</li>
        </ul>

        <h2>2. How We Use Information</h2>
        <ul>
            <li>Authenticate authorized sales representatives and maintain active sessions.</li>
            <li>Record sales invoices, retail outlet visits, inventory allocations, bank deposit slips, and daily settlements.</li>
            <li>Display outlet locations on the route map and provide turn-by-turn directions via external map apps.</li>
            <li>Send operational alerts and administrative notifications.</li>
            <li>Temporarily queue offline transactions on the device when internet connectivity is unavailable and automatically synchronize them once connectivity returns.</li>
        </ul>

        <div class="callout">
            We do <strong>not</strong> sell your personal data, do <strong>not</strong> serve third-party advertisements, and do <strong>not</strong> use your information for ad targeting or cross-app tracking.
        </div>

        <h2>3. Data Sharing &amp; Third-Party Services</h2>
        <p>Operational data is shared only with authorized Sundaram Brothers branch administrators, central agents, and essential infrastructure providers needed to run the App:</p>
        <ul>
            <li><strong>Google Firebase (Cloud Messaging &amp; Remote Config):</strong> Used for push notification delivery and app configuration.</li>
            <li><strong>OpenStreetMap &amp; Google Maps:</strong> Used to display map tiles and open navigation directions to retail outlets.</li>
        </ul>
        <p>We may also disclose information if required by applicable law or legal process.</p>

        <h2>4. Data Security &amp; Offline Storage</h2>
        <p>
            All communications between the App and our servers (<code>https://api.sundarambrothers.com</code>) are encrypted
            in transit using HTTPS/TLS. Authentication tokens and temporary offline transaction queues are stored within the
            App's private device storage. Access to company data is restricted by role-based permissions.
        </p>

        <h2>5. Data Retention &amp; Deletion Requests</h2>
        <p>
            Account profiles and business transaction records are retained as long as required for active distribution operations,
            financial auditing, and statutory accounting compliance.
        </p>
        <p>
            Because representative accounts are managed by Sundaram Brothers administration, you may request account deactivation
            or deletion of personal profile data (such as your profile photo, FCM token, or contact details) by contacting our
            administrator using the contact details below. Financial and tax invoices required by law may be retained in
            accordance with applicable legal obligations.
        </p>

        <h2>6. Children's Privacy</h2>
        <p>
            The SB Distribution App is designed exclusively for authorized adult business personnel (18 years and older) and is
            not intended for children under 13. We do not knowingly collect personal information from children.
        </p>

        <h2>7. Changes to This Privacy Policy</h2>
        <p>
            We may update this Privacy Policy from time to time. Any updates will be published on this page with an updated
            "Last Updated" date.
        </p>

        <h2>8. Contact Us</h2>
        <p>
            If you have questions about this Privacy Policy or would like to request data access or deletion, please contact:<br>
            <strong>Sundaram Brothers — SB Distribution Administration</strong><br>
            Email: <a href="mailto:support@sundarambrothers.com">support@sundarambrothers.com</a><br>
            Website: <a href="https://api.sundarambrothers.com/privacy-policy">https://api.sundarambrothers.com/privacy-policy</a>
        </p>

        <footer>
            &copy; 2026 Sundaram Brothers. All rights reserved.
        </footer>
    </main>
</body>
</html>
