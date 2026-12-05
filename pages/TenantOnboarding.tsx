import React, { FormEvent, useEffect, useState } from 'react';
import { useNavigate } from 'react-router-dom';
import { ArrowLeft, ArrowRight, Check, Eye, EyeOff, ImagePlus, LockKeyhole, Phone, UserRound, X } from 'lucide-react';
import { apiAction } from '../src/services/apiClient';
import { useAuth } from '../src/contexts/AuthProvider';
import Login from './Login';

type Step = 'welcome' | 'profile' | 'security';

export function TenantOnboardingGuard({ children }: { children: React.ReactNode }) {
  const [state, setState] = useState<'checking' | 'setup' | 'ready'>('checking');
  useEffect(() => {
    let alive = true;
    apiAction<{ setupRequired: boolean }>('tenantOnboardingStatus').then((result) => {
      if (alive) setState(result.setupRequired ? 'setup' : 'ready');
    }).catch(() => { if (alive) setState('ready'); });
    return () => { alive = false; };
  }, []);
  if (state === 'checking') return <div className="grid min-h-screen place-items-center bg-[#f5f7f5]"><div className="h-8 w-8 animate-spin rounded-full border-2 border-[#1f7a62] border-t-transparent" /></div>;
  if (state === 'setup') return <TenantOnboarding onComplete={() => setState('ready')} />;
  return <>{children}</>;
}

export function TenantOnboardingGate() {
  const { isLoading, user } = useAuth();
  const [status, setStatus] = useState<'checking' | 'ready' | 'login' | 'error'>('checking');
  const [attempt, setAttempt] = useState(0);
  useEffect(() => {
    let alive = true;
    apiAction<{ setupRequired: boolean }>('tenantOnboardingStatus').then((result) => {
      if (alive) setStatus(result.setupRequired ? 'ready' : 'login');
    }).catch(() => { if (alive) setStatus('error'); });
    return () => { alive = false; };
  }, [attempt]);
  if (isLoading || status === 'checking') return <div className="grid min-h-screen place-items-center bg-[#f5f7f8]"><div className="h-8 w-8 animate-spin rounded-full border-2 border-[#1f7a62] border-t-transparent" /></div>;
  if (user) return <LoginRedirect />;
  if (status === 'login') return <Login />;
  if (status === 'error') return <main className="grid min-h-screen place-items-center bg-[#f5f7f5] p-5"><section className="max-w-md rounded-2xl border border-slate-200 bg-white p-7 text-center shadow-xl"><h1 className="text-xl font-semibold text-slate-900">We couldn’t check this workspace</h1><p className="mt-2 text-sm leading-6 text-slate-500">Check your connection and try again. We’ll verify whether this workspace needs its first administrator.</p><button onClick={() => { setStatus('checking'); setAttempt((value) => value + 1); }} className="mt-5 rounded-xl bg-[#1f7a62] px-5 py-3 text-sm font-semibold text-white hover:bg-[#17664f]">Try again</button></section></main>;
  return <TenantOnboarding />;
}

function LoginRedirect() {
  const navigate = useNavigate();
  useEffect(() => { navigate('/login', { replace: true }); }, [navigate]);
  return null;
}

function TenantOnboarding({ onComplete }: { onComplete?: () => void } = {}) {
  const navigate = useNavigate();
  const { signIn } = useAuth();
  const [step, setStep] = useState<Step>('welcome');
  const [name, setName] = useState('');
  const [phone, setPhone] = useState('');
  const [email, setEmail] = useState('');
  const [image, setImage] = useState('');
  const [imageName, setImageName] = useState('');
  const [password, setPassword] = useState('');
  const [confirm, setConfirm] = useState('');
  const [showPassword, setShowPassword] = useState(false);
  const [error, setError] = useState('');
  const [busy, setBusy] = useState(false);
  const stepIndex = step === 'welcome' ? 0 : step === 'profile' ? 1 : 2;
  const steps = ['Start', 'Details', 'Password'];

  async function choosePhoto(file?: File) {
    if (!file) return;
    if (!['image/jpeg', 'image/png', 'image/webp'].includes(file.type) || file.size > 4 * 1024 * 1024) {
      setError('Choose a JPEG, PNG, or WebP image under 4 MB.'); return;
    }
    const data = await new Promise<string>((resolve, reject) => {
      const reader = new FileReader(); reader.onload = () => resolve(String(reader.result || '')); reader.onerror = reject; reader.readAsDataURL(file);
    });
    setImage(data); setImageName(file.name); setError('');
  }

  async function finish(event: FormEvent) {
    event.preventDefault(); setError('');
    if (!password) { setError('Enter a password.'); return; }
    if (password !== confirm) { setError('Those passwords do not match yet.'); return; }
    setBusy(true);
    try {
      await apiAction('createFirstTenantAdmin', { name: name.trim(), phone: phone.trim(), email: email.trim(), password, imageData: image });
      const session = await signIn(phone.trim(), password);
      if (session.error) throw new Error(session.error.message || 'Your account was created, but sign-in did not finish. Please sign in.');
      onComplete?.();
      navigate('/dashboard', { replace: true });
    } catch (cause) { setError(cause instanceof Error ? cause.message : 'We could not finish setting up your workspace.'); }
    finally { setBusy(false); }
  }

  const inputClass = 'mt-2 block w-full rounded-xl border border-slate-200 bg-white px-4 py-3 text-[15px] text-slate-900 outline-none transition placeholder:text-slate-400 focus:border-[#1f7a62] focus:ring-4 focus:ring-[#1f7a62]/10 disabled:cursor-not-allowed disabled:bg-slate-50 disabled:text-slate-500';
  const buttonClass = 'inline-flex min-h-12 items-center justify-center gap-2 rounded-xl bg-[#1f7a62] px-5 py-3 text-sm font-semibold text-white transition duration-200 hover:-translate-y-0.5 hover:bg-[#17664f] focus-visible:outline focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-[#1f7a62] active:translate-y-0 disabled:cursor-not-allowed disabled:opacity-55 disabled:hover:translate-y-0';

  return <main className="relative min-h-screen overflow-hidden bg-[#f5f4ef] text-slate-900">
    <div aria-hidden="true" className="onboarding-glow pointer-events-none absolute -left-40 -top-48 h-[34rem] w-[34rem] rounded-full bg-[#e6eee6] blur-3xl" />
    <div aria-hidden="true" className="onboarding-glow onboarding-glow-late pointer-events-none absolute -bottom-56 -right-40 h-[36rem] w-[36rem] rounded-full bg-[#f2e7d4] blur-3xl" />
    <div className="relative mx-auto grid min-h-screen max-w-[1360px] items-center gap-10 px-5 py-6 sm:px-8 sm:py-10 lg:grid-cols-[minmax(0,1fr)_minmax(420px,0.82fr)] lg:gap-16 lg:px-14">
      <section className="hidden min-h-[660px] flex-col justify-between py-8 lg:flex" aria-label="About MamePilot">
        <img className="onboarding-enter h-auto w-56 object-contain" src="/uploads/Full Branding.png" alt="MamePilot" />
        <div className="relative mx-auto grid h-[390px] w-full max-w-[500px] place-items-center">
          <div aria-hidden="true" className="absolute inset-[8%] rounded-full border border-[#d9e1d8]" />
          <div aria-hidden="true" className="onboarding-orbit absolute inset-[17%] rounded-full border border-dashed border-[#cbd8cc]" />
          <div aria-hidden="true" className="onboarding-glow absolute h-56 w-56 rounded-full bg-[#f1dfbf]/80 blur-3xl" />
          <div aria-hidden="true" className="absolute h-64 w-64 rounded-full border border-white/80 bg-white/45 shadow-[0_30px_90px_-52px_rgba(28,64,50,0.35)] backdrop-blur-sm" />
          <img className="onboarding-float relative z-10 h-auto w-[250px] object-contain drop-shadow-[0_18px_28px_rgba(34,68,60,0.1)]" src="/uploads/Logo PNG.png" alt="" />
          <span aria-hidden="true" className="onboarding-orbit-dot absolute left-[17%] top-[35%] h-3 w-3 rounded-full bg-[#e5b961]" />
          <span aria-hidden="true" className="onboarding-orbit-dot onboarding-orbit-dot-late absolute bottom-[23%] right-[21%] h-2.5 w-2.5 rounded-full bg-[#5caeaa]" />
        </div>
        <div className="max-w-lg">
          <h1 className="max-w-[13ch] text-[2.65rem] font-semibold leading-[1.08] tracking-[-0.045em] text-[#203c3b]">Sales, stock, and customers in one place.</h1>
          <p className="mt-5 max-w-md text-base leading-7 text-slate-600">Create the first administrator account to start managing your business in MamePilot.</p>
        </div>
      </section>

      <section className="onboarding-enter mx-auto w-full max-w-[520px] rounded-[28px] border border-white/90 bg-white/90 p-6 shadow-[0_28px_90px_-48px_rgba(27,59,48,0.3)] backdrop-blur-md sm:p-9 lg:my-8" aria-label="Create your MamePilot account">
        <div className="mb-8 flex items-center justify-between gap-5">
          <img className="h-auto w-[138px] object-contain lg:hidden" src="/uploads/Full Branding.png" alt="MamePilot" />
          <div className="ml-auto">
            <ol className="flex items-center gap-2" aria-label={`Step ${stepIndex + 1} of 3: ${steps[stepIndex]}`}>
              {steps.map((label, index) => <li key={label} aria-current={index === stepIndex ? 'step' : undefined} className={`flex items-center gap-2 rounded-full px-2.5 py-1.5 text-xs font-medium transition-colors duration-300 ${index === stepIndex ? 'bg-[#eaf2eb] text-[#1f6b55]' : index < stepIndex ? 'text-[#1f6b55]' : 'text-slate-400'}`}>
                <span className={`grid h-5 w-5 place-items-center rounded-full text-[10px] font-bold ${index < stepIndex ? 'bg-[#1f7a62] text-white' : index === stepIndex ? 'bg-[#1f7a62] text-white' : 'bg-slate-100 text-slate-500'}`}>{index < stepIndex ? <Check className="h-3 w-3" /> : index + 1}</span>
                <span className="hidden sm:inline">{label}</span>
              </li>)}
            </ol>
          </div>
        </div>

        {step === 'welcome' && <div key="welcome" className="onboarding-step">
          <div className="mb-6 lg:hidden">
            <p className="text-sm font-medium text-[#1f7a62]">Sales · Inventory · Customers</p>
          </div>
          <h1 className="max-w-[15ch] text-[2rem] font-semibold leading-[1.12] tracking-[-0.04em] text-slate-900 sm:text-[2.25rem]">Set up your workspace</h1>
          <p className="mt-4 max-w-md text-[15px] leading-7 text-slate-600">Create the first administrator account to get started.</p>
          <button type="button" onClick={() => setStep('profile')} className={`${buttonClass} mt-8 w-full`}>
            Set up account <ArrowRight className="h-4 w-4" />
          </button>
        </div>}

        {step === 'profile' && <div key="profile" className="onboarding-step">
          <button type="button" onClick={() => { setError(''); setStep('welcome'); }} className="mb-7 inline-flex min-h-9 items-center gap-1.5 rounded-lg pr-2 text-sm font-medium text-slate-500 transition hover:text-slate-900 focus-visible:outline focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-[#1f7a62]">
            <ArrowLeft className="h-4 w-4" /> Back
          </button>
          <h1 className="text-[2rem] font-semibold leading-tight tracking-[-0.04em] text-slate-900">Your details</h1>
          <p className="mt-3 text-sm leading-6 text-slate-600">Add the contact details for the first administrator.</p>

          <div className="mt-7 flex items-center gap-4">
            <div className="relative">
              <label htmlFor="onboarding-photo" className="group grid h-[76px] w-[76px] cursor-pointer place-items-center overflow-hidden rounded-full border border-dashed border-slate-300 bg-[#f8f8f4] transition hover:border-[#1f7a62] focus-within:outline focus-within:outline-2 focus-within:outline-offset-2 focus-within:outline-[#1f7a62]">
                {image ? <img src={image} alt="Profile preview" className="h-full w-full object-cover" /> : <ImagePlus className="h-6 w-6 text-slate-400 transition group-hover:text-[#1f7a62]" />}
              </label>
              <input id="onboarding-photo" type="file" accept="image/jpeg,image/png,image/webp" className="sr-only" onChange={(e) => void choosePhoto(e.target.files?.[0])} />
              {image && <button type="button" onClick={() => { setImage(''); setImageName(''); }} aria-label="Remove profile photo" className="absolute -right-1 -top-1 grid h-7 w-7 place-items-center rounded-full bg-slate-800 text-white transition hover:bg-slate-700 focus-visible:outline focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-[#1f7a62]">
                <X className="h-3.5 w-3.5" />
              </button>}
            </div>
            <div className="min-w-0">
              <p className="text-sm font-semibold text-slate-800">Profile photo <span className="font-normal text-slate-500">(optional)</span></p>
              <p className="mt-1 max-w-[250px] truncate text-xs text-slate-500">{imageName || 'JPEG, PNG, or WebP, up to 4 MB'}</p>
            </div>
          </div>

          <label className="mt-6 block text-sm font-medium text-slate-800">Your name
            <input autoFocus required value={name} onChange={(e) => setName(e.target.value)} className={inputClass} placeholder="e.g. Ayesha Rahman" autoComplete="name" />
          </label>
          <label className="mt-4 block text-sm font-medium text-slate-800">Phone number
            <input required type="tel" value={phone} onChange={(e) => setPhone(e.target.value)} className={inputClass} placeholder="e.g. 01700 000000" autoComplete="tel" />
          </label>
          <label className="mt-4 block text-sm font-medium text-slate-800">Email <span className="font-normal text-slate-500">(optional)</span>
            <input type="email" value={email} onChange={(e) => setEmail(e.target.value)} className={inputClass} placeholder="you@business.com" autoComplete="email" />
          </label>
          {error && <p role="alert" className="mt-4 rounded-xl border border-rose-200 bg-rose-50 px-3.5 py-3 text-sm text-rose-700">{error}</p>}
          <button type="button" disabled={!name.trim() || !phone.trim()} onClick={() => { setError(''); setStep('security'); }} className={`${buttonClass} mt-7 w-full`}>
            Continue <ArrowRight className="h-4 w-4" />
          </button>
        </div>}

        {step === 'security' && <form key="security" onSubmit={finish} className="onboarding-step">
          <button type="button" onClick={() => { setError(''); setStep('profile'); }} className="mb-7 inline-flex min-h-9 items-center gap-1.5 rounded-lg pr-2 text-sm font-medium text-slate-500 transition hover:text-slate-900 focus-visible:outline focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-[#1f7a62]">
            <ArrowLeft className="h-4 w-4" /> Back
          </button>
          <h1 className="text-[2rem] font-semibold leading-tight tracking-[-0.04em] text-slate-900">Choose a password</h1>
          <p className="mt-3 text-sm leading-6 text-slate-600">You’ll use this with your phone number to sign in.</p>

          <div className="mt-7 flex items-center gap-3 rounded-2xl bg-[#f6f7f2] px-4 py-3.5">
            <div className="grid h-11 w-11 shrink-0 place-items-center overflow-hidden rounded-full bg-[#e3efe7] text-[#1f7a62]">
              {image ? <img src={image} alt="" className="h-full w-full object-cover" /> : <UserRound className="h-5 w-5" />}
            </div>
            <div className="min-w-0">
              <p className="truncate text-sm font-semibold text-slate-800">{name || 'Your name'}</p>
              <p className="truncate text-xs text-slate-500">{phone || 'Your phone number'}</p>
            </div>
            <Check className="ml-auto h-4 w-4 shrink-0 text-[#1f7a62]" />
          </div>

          <label className="mt-6 block text-sm font-medium text-slate-800">Password
            <div className="relative">
              <LockKeyhole className="absolute left-3.5 top-1/2 h-4 w-4 -translate-y-1/2 text-slate-400" />
              <input required type={showPassword ? 'text' : 'password'} value={password} onChange={(e) => setPassword(e.target.value)} className={`${inputClass} pl-10 pr-12`} autoComplete="new-password" placeholder="Enter a password" disabled={busy} />
              <button type="button" onClick={() => setShowPassword(!showPassword)} disabled={busy} className="absolute right-3.5 top-1/2 -translate-y-1/2 rounded-md p-1 text-slate-500 transition hover:text-slate-900 focus-visible:outline focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-[#1f7a62] disabled:cursor-not-allowed disabled:opacity-50" aria-label={showPassword ? 'Hide password' : 'Show password'}>
                {showPassword ? <EyeOff className="h-4 w-4" /> : <Eye className="h-4 w-4" />}
              </button>
            </div>
          </label>
          <label className="mt-4 block text-sm font-medium text-slate-800">Confirm password
            <input required type={showPassword ? 'text' : 'password'} value={confirm} onChange={(e) => setConfirm(e.target.value)} className={inputClass} autoComplete="new-password" placeholder="Enter it again" disabled={busy} />
          </label>
          <div className="mt-4 flex items-center gap-2 text-xs text-slate-500"><Phone className="h-3.5 w-3.5" /> Sign-in number: {phone}</div>
          {error && <p role="alert" className="mt-4 rounded-xl border border-rose-200 bg-rose-50 px-3.5 py-3 text-sm text-rose-700">{error}</p>}
          <button disabled={busy} className={`${buttonClass} mt-7 w-full`}>
            {busy ? <><span className="h-4 w-4 animate-spin rounded-full border-2 border-white/40 border-t-white" /> Creating account…</> : <>Create account <ArrowRight className="h-4 w-4" /></>}
          </button>
        </form>}
      </section>
    </div>
    <style>{`
      @keyframes onboarding-enter { from { opacity: 0; transform: translateY(14px); } to { opacity: 1; transform: translateY(0); } }
      @keyframes onboarding-float { 0%, 100% { transform: translateY(0); } 50% { transform: translateY(-8px); } }
      @keyframes onboarding-orbit { from { transform: rotate(0deg); } to { transform: rotate(360deg); } }
      @keyframes onboarding-glow { 0%, 100% { opacity: .48; transform: scale(.96); } 50% { opacity: .82; transform: scale(1.05); } }
      @keyframes onboarding-drift { 0%, 100% { transform: translate3d(0, 0, 0); } 50% { transform: translate3d(0, -10px, 0); } }
      .onboarding-enter, .onboarding-step { animation: onboarding-enter 560ms cubic-bezier(.2, .75, .25, 1) both; }
      .onboarding-float { animation: onboarding-float 6s ease-in-out infinite; }
      .onboarding-orbit { animation: onboarding-orbit 48s linear infinite; }
      .onboarding-orbit-dot { animation: onboarding-drift 5s ease-in-out infinite; }
      .onboarding-orbit-dot-late { animation-delay: -2.5s; }
      .onboarding-glow { animation: onboarding-glow 9s ease-in-out infinite; }
      .onboarding-glow-late { animation-delay: -4.5s; }
      @media (prefers-reduced-motion: reduce) {
        .onboarding-enter, .onboarding-step, .onboarding-float, .onboarding-orbit, .onboarding-orbit-dot, .onboarding-glow { animation: none !important; }
      }
    `}</style>
  </main>;
}
