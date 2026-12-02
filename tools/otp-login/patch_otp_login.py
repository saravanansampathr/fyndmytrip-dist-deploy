#!/usr/bin/env python3
"""Login with OTP on the portal's sign-in page (frontend/).

Run by tools/build_portal.sh before the bot-check patch (which renames the
bundle). Adds a "Login with OTP instead" button under the password form.
It opens a small form: email or mobile number -> "Send code"
(POST /api/auth/otp/request) -> 6-digit code -> "Verify and sign in"
(POST /api/auth/otp/verify), with a resend countdown and the authenticator
code when the account has 2FA on. A successful sign-in goes through the same
store update and redirect as the password form.
Usage: python3 tools/otp-login/patch_otp_login.py <frontend_dir>
"""
import pathlib
import re
import sys

ROOT = pathlib.Path(sys.argv[1])

COMPONENT = r'''function FmtOtpLogin({onDone:D}){let[o,so]=(0,x.useState)(!1),[l,sl]=(0,x.useState)(``),[c,sc]=(0,x.useState)(``),[t2,st2]=(0,x.useState)(``),[n2,sn2]=(0,x.useState)(!1),[sent,ss]=(0,x.useState)(!1),[note,sn]=(0,x.useState)(``),[err,se]=(0,x.useState)(null),[busy,sb]=(0,x.useState)(!1),[left,sleft]=(0,x.useState)(0);(0,x.useEffect)(()=>{if(left<=0)return;let t=setTimeout(()=>sleft(n=>n-1),1e3);return()=>clearTimeout(t)},[left]);
async function ask(){let{data:r}=await K.post(`/auth/otp/request`,{login:l.trim()});ss(!0);sc(``);sn((r?.message||`We have sent you a 6-digit code.`)+` It works once and expires in 10 minutes.`);sleft(Number(r?.resend_after)||60)}
function fail(n){let d=n?.response?.data;if(n?.response?.status===422&&d?.two_factor_required){sn2(!0);se(`Enter the 6-digit code from your authenticator app.`);return}if(typeof d?.resend_after==`number`)sleft(d.resend_after);se(q(n))}
async function go(e){e.preventDefault();se(null);sb(!0);try{if(!sent){await ask()}else{let{data:r}=await K.post(`/auth/otp/verify`,{login:l.trim(),code:c.trim(),two_factor_code:n2&&t2.trim()||void 0});try{r?.two_factor_setup_required?sessionStorage.setItem(`fmt_2fa_setup`,`1`):sessionStorage.removeItem(`fmt_2fa_setup`)}catch(_){}D(r.user,r.token)}}catch(n){fail(n)}finally{sb(!1)}}
async function again(){se(null);sb(!0);try{await ask()}catch(n){fail(n)}finally{sb(!1)}}
if(!o)return(0,U.jsx)(`div`,{className:`mt-4`,children:(0,U.jsx)(`button`,{type:`button`,"data-otp-open":``,onClick:()=>so(!0),className:`w-full rounded-md border border-slate-300 bg-white px-3 py-2 text-sm font-semibold text-slate-700 hover:bg-slate-50`,children:`Login with OTP instead`})});
return(0,U.jsxs)(`form`,{onSubmit:go,"data-otp-form":``,className:`mt-4 space-y-3 border-t border-slate-200 pt-4`,children:[(0,U.jsx)(`p`,{className:`text-sm font-semibold text-slate-700`,children:`Sign in with a one-time code`}),(0,U.jsx)(`p`,{className:`text-xs text-slate-500`,children:note||`No password needed. Enter the email or mobile number on your account and we will send you a 6-digit code.`}),(0,U.jsx)(Y,{id:`otp-login`,label:`Email or mobile number`,value:l,onChange:e=>{sl(e.target.value);sent&&(ss(!1),sc(``),sn(``),sleft(0))},required:!0,autoComplete:`username`,autoCapitalize:`none`,spellCheck:!1}),sent&&(0,U.jsx)(Y,{id:`otp-code`,label:`6-digit code`,value:c,onChange:e=>sc(e.target.value.replace(/\D/g,``).slice(0,6)),required:!0,inputMode:`numeric`,autoComplete:`one-time-code`}),sent&&n2&&(0,U.jsx)(Y,{id:`otp-2fa`,label:`Code from your authenticator app`,value:t2,onChange:e=>st2(e.target.value),inputMode:`numeric`}),(0,U.jsx)(Jp,{message:err}),(0,U.jsx)(J,{type:`submit`,disabled:busy,className:`w-full`,children:busy?`Please wait…`:sent?`Verify and sign in`:`Send code`}),sent&&(0,U.jsx)(`button`,{type:`button`,onClick:again,disabled:busy||left>0,className:`block w-full text-center text-xs text-brand-teal-dark hover:underline disabled:text-slate-400 disabled:no-underline`,children:left>0?`Send a new code in ${left}s`:`Send a new code`})]})}
'''.replace('\n', '')


def sub_once(s, old, new):
    assert s.count(old) == 1, (s.count(old), old[:90])
    return s.replace(old, new, 1)


def main():
    html = (ROOT / 'index.html').read_text(encoding='utf-8')
    name = re.search(r'/assets/(index-[A-Za-z0-9_-]+\.js)', html).group(1)
    p = ROOT / 'assets' / name
    s = p.read_text(encoding='utf-8')
    if 'function FmtOtpLogin(' in s:
        print('otp-login patch: already applied')
        return

    # The sign-in page: its submit handler signs in with Hf and stores the session with zs.
    m = re.search(r'function (\w+)\(\)\{let\[e,t\]=\(0,x\.useState\)\(``\),\[n,r\]=\(0,x\.useState\)\(``\),\[i,a\]=\(0,x\.useState\)\(null\),\[o,s\]=\(0,x\.useState\)\(!1\),c=Ys\(\),l=ht\(\),\[u\]=Rn\(\),d=u\.get\(`reset`\)===`success`', s)
    assert m, 'portal sign-in page not found'
    s = s.replace(m.group(0), COMPONENT + m.group(0), 1)

    # Under the password form, before "New to ...? Create an account".
    s = sub_once(
        s,
        "children:o?`Signing in…`:`Sign in`})]}),(0,U.jsxs)(`p`,{className:`mt-6 text-center text-sm text-slate-500`,children:[`New to `,f",
        "children:o?`Signing in…`:`Sign in`})]}),(0,U.jsx)(FmtOtpLogin,{onDone:(t,r)=>{c(zs({user:t,token:r}));let i=u.get(`redirect`);"
        "l((()=>{try{return sessionStorage.getItem(`fmt_2fa_setup`)===`1`}catch(_){return!1}})()?`/account-security`:i&&i.startsWith(`/`)?i:`/`)}}),"
        "(0,U.jsxs)(`p`,{className:`mt-6 text-center text-sm text-slate-500`,children:[`New to `,f",
    )
    p.write_text(s, encoding='utf-8')
    print('otp-login patch applied')


if __name__ == '__main__':
    main()
