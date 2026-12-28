# WhatsApp release 10 (demo): files in chats, ticket PDF, settings, new look

- Chats: send pictures (JPG/PNG up to 5 MB) and PDFs (up to 10 MB) with a
  caption, inside the 24-hour window; pictures show inline; saved replies.
- Ticket, voucher or policy PDF right after the confirmation (document_ready,
  PDF header after the 24-hour window); wallet credits (wallet_credited);
  brochure offers with a PDF (offer_brochure).
- Settings tab: Meta's view of the number, which keys are saved (never their
  values), webhook address, WhatsApp profile and photo, Call us number,
  blue tick checklist, saved replies editor.
- WhatsApp-style chat, template gallery with phone previews, broadcast picker
  with a live preview. wa.css v7, wa.js v10, wa-crm.js v10.

Install on demo: upload api-wa10.zip to ~, unzip -o -q api-wa10.zip -d ~/wa10-stage,
bash ~/wa10-stage/apply.sh (backs up to ~/deploy-backups/wa10-demo, copies a
file only where the server copy is the release-9 version, otherwise merges
with diff3 and reports CONFLICT without touching the file).
No migration. Google Analytics / Pixel on the portal is in the pending-items
task's release (with the consent banner), not here.
