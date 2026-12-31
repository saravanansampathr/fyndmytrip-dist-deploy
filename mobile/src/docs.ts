// Download a ticket, voucher or invoice PDF with the sign-in token and open
// the phone's share / preview sheet so it can be saved or sent.
//
// Dec 30: the PDF is fetched with the same request as every other API call
// (fetch, the sign-in token and the website headers) and then written to the
// phone. The file system's own downloader sent its request differently and
// the API answered 401 on a phone right after a booking.
import * as Sharing from 'expo-sharing';
import { File, Paths } from 'expo-file-system';
import { apiHeaders, apiUrl } from './api';

export async function openDocument(path: string, name: string) {
  const safe = name.replace(/[^A-Za-z0-9._-]+/g, '-');
  const res = await fetch(apiUrl(path), { headers: { ...apiHeaders(), Accept: 'application/pdf, application/json' } });
  if (!res.ok) {
    let msg = '';
    try { msg = (await res.json())?.message || ''; } catch { /* not JSON */ }
    if (res.status === 401) throw new Error('Please sign in again to download this. Guests can open it from Find my booking with the link in the booking email.');
    throw new Error(msg || `the server answered ${res.status}. Please try again.`);
  }
  const bytes = new Uint8Array(await res.arrayBuffer());
  const dest = new File(Paths.cache, safe);
  try { if (dest.exists) dest.delete(); } catch { /* fresh file */ }
  dest.create();
  await dest.write(bytes);
  if (await Sharing.isAvailableAsync()) await Sharing.shareAsync(dest.uri, { mimeType: 'application/pdf', UTI: 'com.adobe.pdf', dialogTitle: safe });
}
