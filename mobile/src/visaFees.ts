// Visa price parts, the same rule as the website (tools/service-pages, release t, Dec 23 2026):
// every visa shows the embassy's visa fee + the FyndMyTrip charge + GST (GST is on our charge only).
// A listed visa carries its own parts (visa_fee, our_service_fee, gst_amount). For a country with
// no visa listed yet, GET /visa-service-fees gives our charge and, where confirmed, the embassy fee.
import { useEffect, useState } from 'react';
import { api } from './api';

export type VisaFees = { premium: string; standard: string; gst_percent: string; premium_countries: string[]; country_fees: Record<string, { fee: string; free: boolean; visa?: string }> };
export type VisaSplit = { fee: number; free: boolean; svc: number; gst: number; total: number; gstp: number };

let cache: VisaFees | null = null;
let pending: Promise<VisaFees | null> | null = null;

export function loadVisaFees(): Promise<VisaFees | null> {
  if (cache) return Promise.resolve(cache);
  pending = pending || api('GET', '/visa-service-fees').then((r: any) => (cache = r?.data || null)).catch(() => { pending = null; return null; });
  return pending;
}

export function useVisaFees() {
  const [f, setF] = useState<VisaFees | null>(cache);
  useEffect(() => { if (cache) return; let on = true; loadVisaFees().then((v) => on && v && setF(v)); return () => { on = false; }; }, []);
  return f;
}

/** Our service charge for a country (premium countries cost more). */
export function visaServiceFee(f: VisaFees | null, cc: string) {
  if (!f) return 0;
  return (f.premium_countries || []).includes(String(cc).toUpperCase()) ? +f.premium : +f.standard;
}

/** The three parts for a visa row: a listed visa's own figures, or the country rule; null when the embassy fee is not confirmed. */
export function visaSplit(o: any, f: VisaFees | null): VisaSplit | null {
  if (o && !o.ask && o.visa_fee != null) {
    const fee = Number(o.visa_fee) || 0, svc = Number(o.our_service_fee) || 0, gst = Number(o.gst_amount) || 0;
    return { fee, free: fee <= 0, svc, gst, total: fee + svc + gst, gstp: Number(o.gst_percent) || 0 };
  }
  const cc = String(o?.cc || o?.destination_country || '').toUpperCase();
  const c = f?.country_fees?.[cc];
  if (!f || !c) return null;
  const svc = visaServiceFee(f, cc), fee = Number(c.fee) || 0, gstp = Number(f.gst_percent) || 0;
  const gst = Math.round(svc * gstp) / 100;
  return { fee, free: !!c.free, svc, gst, total: fee + svc + gst, gstp };
}
