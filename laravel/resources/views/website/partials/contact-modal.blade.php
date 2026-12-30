{{-- Contact form shown in a dialog. Every "Book a Demo" and "Contact" button opens it. --}}
<div class="fixed inset-0 z-[100] flex items-center justify-center p-3 sm:p-4 overflow-y-auto" id="ws-contact-modal" data-ws-modal hidden>
    <div aria-hidden="true" class="fixed inset-0 bg-black/70 backdrop-blur-md" data-ws-modal-close></div>
    <div aria-modal="true" class="relative w-full max-w-lg rounded-3xl bg-white dark:bg-[#111222] border border-slate-200 dark:border-white/10 shadow-2xl overflow-hidden my-auto z-10 text-slate-900 dark:text-white" role="dialog" aria-labelledby="ws-contact-title">
        <div class="h-1.5 w-full bg-gradient-to-r from-primary via-indigo-500 to-emerald-500"></div><button aria-label="Close modal" class="absolute top-4 right-4 p-2 rounded-full text-slate-500 hover:text-slate-900 dark:hover:text-white hover:bg-slate-100 dark:hover:bg-white/10 transition-colors z-20 cursor-pointer" type="button" data-ws-modal-close><svg class="h-5 w-5" fill="none" height="24" stroke="currentColor" stroke-linecap="round" stroke-linejoin="round" stroke-width="2" viewBox="0 0 24 24" width="24" xmlns="http://www.w3.org/2000/svg"><path d="M18 6 6 18"/><path d="m6 6 12 12"/></svg></button>
        <div class="p-6 sm:p-8 space-y-5">
            <div class="space-y-1.5 pr-6"><div class="inline-flex items-center gap-1.5 px-2.5 py-0.5 rounded-full bg-primary/10 text-primary text-[11px] font-bold tracking-wide" data-ws-long>
                    <svg class="h-3 w-3" fill="none" height="24" stroke="currentColor" stroke-linecap="round" stroke-linejoin="round" stroke-width="2" viewBox="0 0 24 24" width="24" xmlns="http://www.w3.org/2000/svg"><path d="M11.017 2.814a1 1 0 0 1 1.966 0l1.051 5.558a2 2 0 0 0 1.594 1.594l5.558 1.051a1 1 0 0 1 0 1.966l-5.558 1.051a2 2 0 0 0-1.594 1.594l-1.051 5.558a1 1 0 0 1-1.966 0l-1.051-5.558a2 2 0 0 0-1.594-1.594l-5.558-1.051a1 1 0 0 1 0-1.966l5.558-1.051a2 2 0 0 0 1.594-1.594z"/><path d="M20 2v4"/><path d="M22 4h-4"/><circle cx="4" cy="20" r="2"/></svg>
                    <span>PRIORITY DEMO &amp; PRICING</span>
                </div>
                <h2 class="font-heading font-extrabold text-xl sm:text-2xl text-slate-900 dark:text-white tracking-tight" id="ws-contact-title" data-ws-modal-title>Experience {{ $brand }} Live</h2>
                <p class="text-xs text-slate-600 dark:text-slate-300 leading-relaxed" data-ws-modal-text>Get a personalized 15-minute walkthrough of sub-60s round-robin routing, WhatsApp automation, and broker commission ledger.</p>
                <p class="ws-interest" data-ws-interest-line hidden></p>
            </div>
            <form class="space-y-3.5" method="post" action="{{ route('website.contact') }}" data-ws-lead-form>@csrf
<input type="hidden" name="source" value="demo">
<input type="hidden" name="page" value="{{ $page }}">
<input type="hidden" name="interest" value="" data-ws-interest-field>
<div class="ws-hp" aria-hidden="true"><label>Website<input type="text" name="website" tabindex="-1" autocomplete="off"></label></div>
                <div class="space-y-1"><label class="text-xs font-semibold text-slate-700 dark:text-slate-300 flex items-center gap-1.5" for="ws-demo-name">
                        <svg class="h-3.5 w-3.5 text-primary" fill="none" height="24" stroke="currentColor" stroke-linecap="round" stroke-linejoin="round" stroke-width="2" viewBox="0 0 24 24" width="24" xmlns="http://www.w3.org/2000/svg"><path d="M19 21v-2a4 4 0 0 0-4-4H9a4 4 0 0 0-4 4v2"/><circle cx="12" cy="7" r="4"/></svg>
                        <span>Full Name <span class="text-rose-500">*</span></span>
                    </label><input class="flex w-full border px-3 py-1 shadow-xs focus-visible:outline-none focus-visible:ring-1 focus-visible:ring-ring h-10 text-xs sm:text-sm bg-slate-50 dark:bg-white/[0.04] border-slate-200 dark:border-white/10 rounded-xl" id="ws-demo-name" placeholder="e.g. Vikram Sharma" required name="name" autocomplete="name" maxlength="120"></div>
                <div class="grid grid-cols-1 sm:grid-cols-2 gap-3">
                    <div class="space-y-1"><label class="text-xs font-semibold text-slate-700 dark:text-slate-300 flex items-center gap-1.5" for="ws-demo-phone">
                            <svg class="h-3.5 w-3.5 text-primary" fill="none" height="24" stroke="currentColor" stroke-linecap="round" stroke-linejoin="round" stroke-width="2" viewBox="0 0 24 24" width="24" xmlns="http://www.w3.org/2000/svg"><path d="M13 2a9 9 0 0 1 9 9"/><path d="M13 6a5 5 0 0 1 5 5"/><path d="M13.832 16.568a1 1 0 0 0 1.213-.303l.355-.465A2 2 0 0 1 17 15h3a2 2 0 0 1 2 2v3a2 2 0 0 1-2 2A18 18 0 0 1 2 4a2 2 0 0 1 2-2h3a2 2 0 0 1 2 2v3a2 2 0 0 1-.8 1.6l-.468.351a1 1 0 0 0-.292 1.233 14 14 0 0 0 6.392 6.384"/></svg>
                            <span>Phone / WhatsApp <span class="text-rose-500">*</span></span>
                        </label><div class="relative"><span class="absolute left-3 top-1/2 -translate-y-1/2 text-xs font-bold text-slate-500">+91</span><input class="flex w-full border px-3 py-1 shadow-xs focus-visible:outline-none focus-visible:ring-1 focus-visible:ring-ring pl-12 h-10 text-xs sm:text-sm bg-slate-50 dark:bg-white/[0.04] border-slate-200 dark:border-white/10 rounded-xl" id="ws-demo-phone" placeholder="97112 98017" required type="tel" name="phone" autocomplete="tel-national" inputmode="numeric" maxlength="15" pattern="[0-9 ]{10,15}" title="Enter a 10-digit mobile number"></div></div>
                    <div class="space-y-1"><label class="text-xs font-semibold text-slate-700 dark:text-slate-300 flex items-center gap-1.5" for="ws-demo-email">
                            <svg class="h-3.5 w-3.5 text-primary" fill="none" height="24" stroke="currentColor" stroke-linecap="round" stroke-linejoin="round" stroke-width="2" viewBox="0 0 24 24" width="24" xmlns="http://www.w3.org/2000/svg"><path d="m22 7-8.991 5.727a2 2 0 0 1-2.009 0L2 7"/><rect height="16" rx="2" width="20" x="2" y="4"/></svg>
                            <span>Work Email</span>
                        </label><input class="flex w-full border px-3 py-1 shadow-xs focus-visible:outline-none focus-visible:ring-1 focus-visible:ring-ring h-10 text-xs sm:text-sm bg-slate-50 dark:bg-white/[0.04] border-slate-200 dark:border-white/10 rounded-xl" id="ws-demo-email" placeholder="vikram@company.com" type="email" name="email" autocomplete="email" maxlength="254"></div>
                </div>
                <div class="grid grid-cols-1 sm:grid-cols-2 gap-3" data-ws-long>
                    <div class="space-y-1"><label class="text-xs font-semibold text-slate-700 dark:text-slate-300 flex items-center gap-1.5" for="ws-demo-industry">
                            <svg class="h-3.5 w-3.5 text-primary" fill="none" height="24" stroke="currentColor" stroke-linecap="round" stroke-linejoin="round" stroke-width="2" viewBox="0 0 24 24" width="24" xmlns="http://www.w3.org/2000/svg"><path d="M12 10h.01"/><path d="M12 14h.01"/><path d="M12 6h.01"/><path d="M16 10h.01"/><path d="M16 14h.01"/><path d="M16 6h.01"/><path d="M8 10h.01"/><path d="M8 14h.01"/><path d="M8 6h.01"/><path d="M9 22v-3a1 1 0 0 1 1-1h4a1 1 0 0 1 1 1v3"/><rect height="20" rx="2" width="16" x="4" y="2"/></svg>
                            <span>Industry / Vertical</span>
                        </label><select class="w-full h-10 text-xs bg-slate-50 dark:bg-[#17192f] border border-slate-200 dark:border-white/10 rounded-xl px-3 text-slate-900 dark:text-white focus:outline-none focus:ring-1 focus:ring-primary" id="ws-demo-industry" name="industry"><option class="bg-white dark:bg-[#17192f]" selected value="Real Estate Developers &amp; Mandates">Real Estate Developers &amp; Mandates</option><option class="bg-white dark:bg-[#17192f]" value="Education &amp; EdTech">Education &amp; EdTech</option><option class="bg-white dark:bg-[#17192f]" value="Channel Partner Brokerages">Channel Partner Brokerages</option><option class="bg-white dark:bg-[#17192f]" value="Finance &amp; Loan Distributors">Finance &amp; Loan Distributors</option><option class="bg-white dark:bg-[#17192f]" value="Healthcare &amp; Clinics">Healthcare &amp; Clinics</option><option class="bg-white dark:bg-[#17192f]" value="Other High-Growth Business">Other High-Growth Business</option></select></div>
                    <div class="space-y-1"><label class="text-xs font-semibold text-slate-700 dark:text-slate-300 flex items-center gap-1.5" for="ws-demo-team">
                            <svg class="h-3.5 w-3.5 text-primary" fill="none" height="24" stroke="currentColor" stroke-linecap="round" stroke-linejoin="round" stroke-width="2" viewBox="0 0 24 24" width="24" xmlns="http://www.w3.org/2000/svg"><path d="M8 2v3"/><path d="M16 2v3"/><rect height="18" rx="2" width="18" x="3" y="3"/><path d="M3 9h18"/></svg>
                            <span>Team Size / Leads</span>
                        </label><select class="w-full h-10 text-xs bg-slate-50 dark:bg-[#17192f] border border-slate-200 dark:border-white/10 rounded-xl px-3 text-slate-900 dark:text-white focus:outline-none focus:ring-1 focus:ring-primary" id="ws-demo-team" name="team_size"><option class="bg-white dark:bg-[#17192f]" value="1 - 10 Reps (< 500 leads/mo)">1 - 10 Reps (&lt; 500 leads/mo)</option><option class="bg-white dark:bg-[#17192f]" selected value="11 - 50 Reps (500 - 3,000 leads/mo)">11 - 50 Reps (500 - 3,000 leads/mo)</option><option class="bg-white dark:bg-[#17192f]" value="51 - 200 Reps (3,000 - 15,000 leads/mo)">51 - 200 Reps (3,000 - 15,000 leads/mo)</option><option class="bg-white dark:bg-[#17192f]" value="200+ Reps Enterprise (> 15,000 leads/mo)">200+ Reps Enterprise (&gt; 15,000 leads/mo)</option></select></div>
                </div><button class="inline-flex items-center justify-center gap-2 whitespace-nowrap focus-visible:outline-none focus-visible:ring-1 focus-visible:ring-ring disabled:pointer-events-none disabled:opacity-50 [&amp;_svg]:pointer-events-none [&amp;_svg]:size-4 [&amp;_svg]:shrink-0 w-full h-11 text-xs sm:text-sm font-bold bg-primary hover:bg-primary/90 text-primary-foreground rounded-xl shadow-lg shadow-primary/20 gap-2 cursor-pointer mt-1" type="submit">
                    <span data-ws-modal-submit>Confirm Live 1-on-1 Walkthrough</span>
                    <svg class="h-4 w-4" fill="none" height="24" stroke="currentColor" stroke-linecap="round" stroke-linejoin="round" stroke-width="2" viewBox="0 0 24 24" width="24" xmlns="http://www.w3.org/2000/svg"><path d="M5 12h14"/><path d="m12 5 7 7-7 7"/></svg>
                </button><p class="ws-form-status" data-ws-form-status role="status" hidden></p>
                <div class="flex items-center justify-center gap-3 pt-2 text-[10px] text-slate-500 dark:text-slate-400" data-ws-long>
                    <span class="flex items-center gap-1">
                        <svg class="h-3.5 w-3.5 text-emerald-500" fill="none" height="24" stroke="currentColor" stroke-linecap="round" stroke-linejoin="round" stroke-width="2" viewBox="0 0 24 24" width="24" xmlns="http://www.w3.org/2000/svg"><path d="M20 13c0 5-3.5 7.5-7.66 8.95a1 1 0 0 1-.67-.01C7.5 20.5 4 18 4 13V6a1 1 0 0 1 1-1c2 0 4.5-1.2 6.24-2.72a1.17 1.17 0 0 1 1.52 0C14.51 3.81 17 5 19 5a1 1 0 0 1 1 1z"/><path d="m9 12 2 2 4-4"/></svg>100% Free &amp; Zero Spam</span>
                    <span>•</span>
                    <span>15-Minute Guaranteed Response</span>
                    <span>•</span>
                    <span>AWS Mumbai ISO Compliant</span>
                </div>
            </form>
        </div>
    </div>
</div>
