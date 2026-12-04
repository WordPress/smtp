=== SMTP ===

Contributors:      wordpressdotorg
Tested up to:      7.2
Stable tag:        1.2.0
Requires at least: 6.3
Requires PHP:      7.4
License:           GPLv2 or later
License URI:       https://www.gnu.org/licenses/gpl-2.0.html
Tags:              smtp, email, mail, wp_mail, log

Send WordPress emails through an SMTP server, with an extensible provider API and a simple email log.

== Description ==

SMTP is a minimal, community-maintained plugin that sends the emails of your site through the SMTP server of your choice.

* **Simple settings:** host, port, encryption, authentication, From email and From name, Return-Path and Reply-To under _Tools > SMTP_.
* **Google (Gmail API):** send through a Google Workspace or Gmail account over the Gmail API with OAuth 2.0, without SMTP passwords.
* **Constants support:** define `SMTP_HOST`, `SMTP_PORT`, `SMTP_ENCRYPTION`, `SMTP_USER`, `SMTP_PASSWORD`, `SMTP_FROM_EMAIL`, `SMTP_FROM_NAME`, `SMTP_FORCE_FROM_EMAIL`, `SMTP_FORCE_FROM_NAME`, `SMTP_RETURN_PATH`, `SMTP_REPLY_TO`, `SMTP_FORCE_REPLY_TO` and `SMTP_REPLY_TO_SENDER` in `wp-config.php` to override the saved values. Recommended for production, so credentials stay out of the database.
* **Email log:** every email sent with `wp_mail()` is logged with its recipient, subject, status and error. The message body and attachments are never stored. Entries are deleted after 30 days.
* **Alerts:** get a Slack message or a text message through Twilio when an email fails to send, so a broken mailer does not go unnoticed. Developers can add more channels.
* **Test email:** send a test message to yourself and see the connection log and a hint on what to check if something goes wrong. Credentials are redacted.
* **WP-CLI:** configure the plugin, send a test email and check the status from the command line.
* **Extensible:** developers can add more providers. See the technical documentation on [GitHub](https://github.com/wordpress/smtp).

The plugin does nothing until a host is configured, so activating it never breaks your site's email.

== Installation ==

1. Upload the plugin to the `/wp-content/plugins/` directory, or install it from the Plugins screen.
2. Activate the plugin.
3. Go to _Tools > SMTP_ and enter your SMTP server details.
4. Use the _Test_ tab to send yourself an email.

== Frequently Asked Questions ==

= Where are my credentials stored? =

Passwords can be defined with the `SMTP_PASSWORD` constant in `wp-config.php`. Otherwise they are stored in the database, in an option that is not loaded on every request.

= I was using the previous SMTP plugin. Do I lose my settings? =

No. When this version loads for the first time it imports your host, port, encryption, username and password, and keeps sending email as the first user of the site, like before. You will see a notice with a link to review the settings. If your server can no longer decrypt the old password, the notice asks you to enter it again. Your old settings are left untouched.

= How do I send through Google (Gmail API)? =

1. In the Google Cloud console, create a project, enable the Gmail API and create an OAuth client ID of type _Web application_.
2. Get a refresh token for the account that sends the email, with the `https://www.googleapis.com/auth/gmail.send` scope. For example, with the [OAuth 2.0 Playground](https://developers.google.com/oauthplayground/): use your own OAuth credentials and add `https://developers.google.com/oauthplayground` as an authorized redirect URI of the client.
3. Under _Tools > SMTP_, pick _Google (Gmail API)_ and enter the client ID, client secret and refresh token, or define `SMTP_GOOGLE_CLIENT_ID`, `SMTP_GOOGLE_CLIENT_SECRET` and `SMTP_GOOGLE_REFRESH_TOKEN` in `wp-config.php`.

Gmail sends from the account of the refresh token. Another From address only works when it is one of the verified _Send mail as_ addresses of that account. Refresh tokens of OAuth clients in _Testing_ publishing status expire after 7 days.

= How do I get alerts by SMS? =

Alerts are sent through the Twilio Messaging API, with no other service in between. You need a Twilio account, and Twilio charges for the messages.

1. In the Twilio Console, copy the Account SID, then create an API key. The Auth Token of the account also works.
2. Buy a phone number that can send SMS. To use a Messaging Service instead, create it and add such a number to its sender pool. Some countries require a registered sender before messages are delivered.
3. Under _Tools > SMTP > Alerts_, pick _Twilio SMS_ and enter the Account SID, the API key SID and secret, the sender and up to 5 recipient numbers.
4. Save, then send a test alert.

A message has at most 306 characters, usually two SMS parts. It can take more parts with characters such as brackets, emoji or non-Latin letters, or with some senders such as US toll-free numbers. Twilio charges for each part. A successful test means Twilio accepted the message; delivery problems are shown in the Twilio Console. Trial accounts can only send to verified numbers.

When an alert is sent, the site name, the error, the recipients and subject of the failed email and the recipient numbers of the alert are sent to Twilio. See the [Twilio Terms of Service](https://www.twilio.com/en-us/legal/tos) and the [Twilio Privacy Notice](https://www.twilio.com/en-us/legal/privacy).

= Does it support providers that use an HTTP API instead of SMTP? =

Yes, for developers. A provider can send the email through an API instead of SMTP, while the email log, the alerts and the test email keep working. The plugin ships with Generic SMTP and Google (Gmail API). See the technical documentation on [GitHub](https://github.com/wordpress/smtp).

== Contributing ==

SMTP is developed in the open. Bug reports, ideas and pull requests are welcome at [github.com/wordpress/smtp](https://github.com/wordpress/smtp).

== Changelog ==

= 1.3.0 =

* Multiple connections: add mailboxes with their own provider, credentials, From address and sending limits, and pick one per email with `wp_smtp_mail()` or the `smtp_connection_for_email` filter. The existing settings become the default connection.
* Developers can react when an email falls back to the default connection with the `smtp_connection_fallback` action.
* Developers can add providers that send through an HTTP API instead of SMTP, with the new `send` callback. The email log, alerts and test email work with them too.
* New Google (Gmail API) provider: send through a Google account with OAuth 2.0.
* A saved password or alert channel secret can now be removed from the settings screen with the new Remove checkbox.
* Every configured alert channel has its own test button, so you can test a channel before you save it as the selected one.
* The suggested privacy policy text names the service that alerts are sent to.
* Developers can build alert channels for HTTP APIs on the new `Http_Channel` and `Alert_Message` classes.
* Alerts tab: get a text message through Twilio when an email fails to send.

= 1.2.0 =

* Initial release, maintained by the WordPress Plugins Team and the community.
* Settings of the previous SMTP plugin are imported automatically.
* Alerts tab: get notified on Slack when an email fails to send.
* Providers can declare their sending limits (per second, minute, hour and day, and concurrency). Administrators can override them, and other plugins read them with `wp_smtp_get_rate_limits()` or the `smtp_rate_limits` filter.
* With authentication on, mail goes through SMTP only once a username and password are saved. Until then, the default mailer and From address are kept.
