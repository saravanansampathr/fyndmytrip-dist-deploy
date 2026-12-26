# WhatsApp release 8 (demo): one address, one login, Automations tab

- The CRM's own WhatsApp page (/whatsapp) is the only way in; /wa/ and
  /api/whatsapp/open send people there. The inbox page is public/wa/inbox.html,
  served only framed by the CRM (/api/whatsapp/embed).
- Automations tab: each automatic message and the bot on/off, per business.
- wa8b.zip: Automations tab layout fix (css, js, inbox.html).
- wa8c.zip: inbox no longer sticks on "Opening WhatsApp" after a reload (token kept in memory only).

Install (as done on demo, Dec 26): stage api-wa8.zip, compare with the server,
merge routes/api.php into the server's own copy (it carries the legal pages
routes), back up, copy. Portal: run tools/whatsapp-inbox/patch_whatsapp_inbox.py
on the server's portal folder (copy its fmt-data-transfer.js next to
tools/data-transfer/ first), then point seo/shell.html at the new bundle with
the fmt-whatsapp.js tag and add /whatsapp next to /money-approvals in
seo/pages.json (the page handler serves every path through seo/shell.html).
Backups: ~/deploy-backups/wa8-demo (api-before.zip, portal-before.zip,
shell-before.html, pages-before.json).
