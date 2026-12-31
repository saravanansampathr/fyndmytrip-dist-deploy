// Builds the social icons used in every email footer
// (frontend/email/social/*.png, served by the website as /email/social/*.png).
// Round icon in the network's own colour with a white mark, 64x64 (shown at 28px).
// Marks come from simple-icons (CC0); LinkedIn is drawn here (simple-icons dropped it).
//
//   cd tools/email && npm install --no-save simple-icons @resvg/resvg-js && node make_social_icons.js
const fs = require('fs');
const path = require('path');
const si = require('simple-icons');
const { Resvg } = require('@resvg/resvg-js');

const out = path.resolve(__dirname, '../../frontend/email/social');
fs.mkdirSync(out, { recursive: true });

const linkedinMark = 'M5.3 3.2a2.2 2.2 0 1 1 0 4.4 2.2 2.2 0 0 1 0-4.4zM3.4 9h3.8v12H3.4zM9.6 9h3.6v1.7c.6-1 1.9-2 3.9-2 4 0 4.7 2.6 4.7 6V21h-3.8v-5.5c0-1.3 0-3-1.8-3s-2.1 1.4-2.1 2.9V21H9.6z';

const icons = {
  facebook: { hex: '0866FF', path: si.siFacebook.path },
  instagram: { hex: 'E4405F', path: si.siInstagram.path },
  x: { hex: '000000', path: si.siX.path },
  linkedin: { hex: '0A66C2', path: linkedinMark },
  youtube: { hex: 'FF0000', path: si.siYoutube.path },
  whatsapp: { hex: '25D366', path: si.siWhatsapp.path },
};

for (const [name, { hex, path: d }] of Object.entries(icons)) {
  // 24-unit marks scaled to 34px inside a 64px circle.
  const svg = `<svg xmlns="http://www.w3.org/2000/svg" width="64" height="64" viewBox="0 0 64 64">
  <circle cx="32" cy="32" r="32" fill="#${hex}"/>
  <g transform="translate(15 15) scale(1.4167)"><path d="${d}" fill="#ffffff"/></g>
</svg>`;
  const png = new Resvg(svg, { fitTo: { mode: 'width', value: 64 } }).render().asPng();
  fs.writeFileSync(path.join(out, `${name}.png`), png);
  console.log(name, png.length, 'bytes');
}
