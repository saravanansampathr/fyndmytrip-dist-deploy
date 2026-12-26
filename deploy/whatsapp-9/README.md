# WhatsApp release 9 (demo): pay from chat, AI switch, offer flyers

- Pay from chat: "pay" in the chat or "Send payment link" on a held booking sends
  a signed 24-hour link (/api/whatsapp/pay/{booking}) that opens the payment
  gateway's own page; /api/whatsapp/paid offers "Back to WhatsApp". No card,
  CVV, OTP or PIN is ever asked for in WhatsApp.
- Automations tab: AI travel assistant on/off for WhatsApp (platform super admin).
- Offer flyer template (offer_flyer): picture on top, voucher code from the CRM's
  coupons, buttons Book now (page on the site), Call us (WHATSAPP_CALL_NUMBER),
  Stop offers. Flyers upload to storage/app/public/wa-flyers.

Installed on demo Dec 26 like release 8 (stage, compare, merge routes/api.php
into the server copy, back up to ~/deploy-backups/wa9-demo, copy, optimize:clear).
