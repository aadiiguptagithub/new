{{-- Home: lead-to-close workflow tabs. --}}
<div class="w-full ws-enter"><section id="problem-fix" class="relative flex flex-col justify-center py-12 sm:py-16 lg:py-20 px-4 sm:px-6 overflow-hidden bg-gradient-to-b from-[#0A0A0F] via-[#0E0E18] to-[#07070B] text-white w-full">
        <div class="absolute left-1/2 -top-40 -translate-x-1/2 w-[850px] h-[520px] max-w-[120vw] rounded-full bg-gradient-to-b from-indigo-500/15 via-purple-500/10 to-transparent blur-[100px] pointer-events-none" aria-hidden="true"></div>
        <div class="absolute -left-40 bottom-0 w-[550px] h-[450px] rounded-full bg-rose-500/8 blur-[110px] pointer-events-none" aria-hidden="true"></div>
        <div class="max-w-7xl mx-auto relative z-10 space-y-6 sm:space-y-8 w-full">
            <div class="text-center max-w-3xl mx-auto space-y-2"><div class="inline-flex items-center gap-1.5 px-3 py-1 rounded-full bg-purple-500/10 border border-purple-500/25 text-purple-300 text-[11px] font-bold uppercase tracking-widest font-mono">
                    <svg xmlns="http://www.w3.org/2000/svg" width="24" height="24" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" class="lucide lucide-zap h-3 w-3 text-purple-400" aria-hidden="true"><path d="M15.914 4a1.5 1.5 0 00-2.474-1.561l-9 9A1.5 1.5 0 005.5 14h4.002a.5.5 0 01.471.666L8.086 20a1.5 1.5 0 002.475 1.56l9-9A1.5 1.5 0 0018.5 10h-3.997a.5.5 0 01-.472-.667z"/></svg>
                    <span>From Lead to Close</span>
                </div>
                <h2 class="text-2xl sm:text-3xl md:text-4xl font-heading font-extrabold tracking-tight leading-[1.15]"> From the first lead to the <span class="bg-gradient-to-r from-[#FF9A7D] via-[#F0604A] to-[#E24A34] bg-clip-text text-transparent">final deal.</span></h2>
                <p class="text-xs sm:text-sm text-[#9A9CAE] max-w-xl mx-auto leading-relaxed px-2 sm:px-0"> Capture every enquiry, automate the busywork, stay on top of follow-ups and see the full picture — all in one place.</p>
            </div>
            <div class="w-full py-1">
                <div role="tablist" aria-label="From lead to close" class="workflow-tabs grid grid-cols-2 sm:flex sm:items-center sm:justify-center gap-2 sm:gap-2.5 max-w-2xl mx-auto">
                    <button type="button" role="tab" id="workflow-tab-lead-capture" aria-selected="true" aria-controls="workflow-panel-lead-capture" tabindex="0" class="group flex items-center justify-center sm:justify-start gap-1.5 sm:gap-2 px-2.5 sm:px-3.5 py-2 rounded-xl sm:rounded-full transition-all text-xs font-bold cursor-pointer bg-gradient-to-r from-primary to-sky-600 text-white shadow-md shadow-primary/25 border border-cyan-400/40 scale-[1.02] sm:scale-105">
                        <span class="w-4.5 h-4.5 rounded-full flex items-center justify-center text-[10px] font-mono font-bold shrink-0 bg-white text-primary">01</span>
                        <span class="tracking-tight text-[11px] sm:text-xs truncate">Lead capture</span>
                    </button>
                    <button type="button" role="tab" id="workflow-tab-lead-automation" aria-selected="false" aria-controls="workflow-panel-lead-automation" tabindex="-1" class="group flex items-center justify-center sm:justify-start gap-1.5 sm:gap-2 px-2.5 sm:px-3.5 py-2 rounded-xl sm:rounded-full transition-all text-xs font-bold cursor-pointer bg-white/5 text-[#8F92A6] hover:bg-white/10 hover:text-white border border-white/8">
                        <span class="w-4.5 h-4.5 rounded-full flex items-center justify-center text-[10px] font-mono font-bold shrink-0 bg-white/10 text-white/70">02</span>
                        <span class="tracking-tight text-[11px] sm:text-xs truncate">Lead automation</span>
                    </button>
                    <button type="button" role="tab" id="workflow-tab-follow-up-sla" aria-selected="false" aria-controls="workflow-panel-follow-up-sla" tabindex="-1" class="group flex items-center justify-center sm:justify-start gap-1.5 sm:gap-2 px-2.5 sm:px-3.5 py-2 rounded-xl sm:rounded-full transition-all text-xs font-bold cursor-pointer bg-white/5 text-[#8F92A6] hover:bg-white/10 hover:text-white border border-white/8">
                        <span class="w-4.5 h-4.5 rounded-full flex items-center justify-center text-[10px] font-mono font-bold shrink-0 bg-white/10 text-white/70">03</span>
                        <span class="tracking-tight text-[11px] sm:text-xs truncate">Follow-up SLA</span>
                    </button>
                    <button type="button" role="tab" id="workflow-tab-owner-visibility" aria-selected="false" aria-controls="workflow-panel-owner-visibility" tabindex="-1" class="group flex items-center justify-center sm:justify-start gap-1.5 sm:gap-2 px-2.5 sm:px-3.5 py-2 rounded-xl sm:rounded-full transition-all text-xs font-bold cursor-pointer bg-white/5 text-[#8F92A6] hover:bg-white/10 hover:text-white border border-white/8">
                        <span class="w-4.5 h-4.5 rounded-full flex items-center justify-center text-[10px] font-mono font-bold shrink-0 bg-white/10 text-white/70">04</span>
                        <span class="tracking-tight text-[11px] sm:text-xs truncate">Owner visibility</span>
                    </button>
                </div>
            </div><div class="workflow-panels relative">
                <div aria-labelledby="workflow-tab-lead-capture" class="workflow-panel grid lg:grid-cols-12 gap-5 lg:gap-6 items-stretch" id="workflow-panel-lead-capture" role="tabpanel" tabindex="0" data-ws-workflow-panel="0">
                    <div class="lg:col-span-6 rounded-2xl bg-gradient-to-b from-[#141422] to-[#0E0E18] border border-white/10 shadow-2xl p-4 sm:p-5 lg:p-6 flex flex-col justify-between space-y-4 relative overflow-hidden">
                        <div class="absolute left-0 top-5 bottom-5 w-1 bg-gradient-to-b from-[#F0604A] via-[#F0604A]/50 to-transparent rounded-r"></div>
                        <div class="space-y-3 relative z-10 pl-2">
                            <div class="flex items-center gap-2 flex-wrap">
                                <span class="inline-flex items-center gap-1 font-mono text-[10px] font-extrabold uppercase tracking-widest text-[#FF9A7D] bg-rose-500/15 border border-rose-500/30 px-2 py-0.5 rounded">
                                    <svg class="h-3 w-3" fill="none" height="24" stroke="currentColor" stroke-linecap="round" stroke-linejoin="round" stroke-width="2" viewBox="0 0 24 24" width="24" xmlns="http://www.w3.org/2000/svg"><path d="m21.73 18-8-14a2 2 0 0 0-3.48 0l-8 14A2 2 0 0 0 4 21h16a2 2 0 0 0 1.73-3"/><path d="M12 9v4"/><path d="M12 17h.01"/></svg>Lead capture</span>
                                <span class="text-[10.5px] text-white/40 font-mono">· Leads are coming from multiple channels</span>
                            </div>
                            <h3 class="text-base sm:text-lg lg:text-xl font-heading font-extrabold text-white leading-snug">Capture all your leads in one place.</h3>
                            <p class="text-xs text-[#B0B2C2] leading-relaxed">Connect 16+ lead sources and capture every lead in real time. All leads come directly into your CRM within 2 seconds.</p>
                            <div class="grid gap-3 my-6 ws-cols-2">
                                <div class="flex min-w-0 flex-col sm:flex-row items-center sm:items-center text-center sm:text-left gap-2 sm:gap-2.5 min-h-[76px] p-2 sm:p-3 rounded-[12px] border border-[#008fda] bg-gradient-to-r from-[#08253c] to-[#091526]">
                                    <div class="w-8 h-8 sm:w-9 sm:h-9 shrink-0 flex items-center justify-center rounded-[9px] text-lg sm:text-xl bg-[#0877bd55] text-[#7ce2ff]"><x-icon name="plug" /></div>
                                    <div class="min-w-0 w-full"><strong class="block text-sm sm:text-lg font-extrabold leading-tight tracking-tight break-words">16+</strong><small class="block mt-0.5 text-[9px] sm:text-[11px] leading-tight break-words text-[#a9e8ff]">Sources Integration</small></div>
                                </div>
                                <div class="flex min-w-0 flex-col sm:flex-row items-center sm:items-center text-center sm:text-left gap-2 sm:gap-2.5 min-h-[76px] p-2 sm:p-3 rounded-[12px] border border-[#8c38ff] bg-gradient-to-r from-[#21103d] to-[#111020]">
                                    <div class="w-8 h-8 sm:w-9 sm:h-9 shrink-0 flex items-center justify-center rounded-[9px] text-lg sm:text-xl bg-[#7826b955] text-[#d7a7ff]"><x-icon name="bolt" /></div>
                                    <div class="min-w-0 w-full"><strong class="block text-sm sm:text-lg font-extrabold leading-tight tracking-tight break-words">2 Seconds</strong><small class="block mt-0.5 text-[9px] sm:text-[11px] leading-tight break-words text-[#d3b8ff]">Lead Capture Time</small></div>
                                </div>
                            </div>
                            <div class="pt-2.5 border-t border-white/10 space-y-2">
                                <div class="flex items-center gap-2">
                                    <span class="h-px flex-1 bg-gradient-to-r from-emerald-500/30 to-transparent"></span>
                                    <span class="inline-flex items-center gap-1.5 text-[10px] font-mono font-bold tracking-widest text-emerald-400 uppercase bg-emerald-500/10 px-2 py-0.5 rounded border border-emerald-500/20">
                                        <svg class="h-3 w-3" fill="none" height="24" stroke="currentColor" stroke-linecap="round" stroke-linejoin="round" stroke-width="2" viewBox="0 0 24 24" width="24" xmlns="http://www.w3.org/2000/svg"><path d="M20 13c0 5-3.5 7.5-7.66 8.95a1 1 0 0 1-.67-.01C7.5 20.5 4 18 4 13V6a1 1 0 0 1 1-1c2 0 4.5-1.2 6.24-2.72a1.17 1.17 0 0 1 1.52 0C14.51 3.81 17 5 19 5a1 1 0 0 1 1 1z"/><path d="m9 12 2 2 4-4"/></svg>The {{ $brand }} Fix</span>
                                    <span class="h-px flex-1 bg-gradient-l from-emerald-500/30 to-transparent"></span>
                                </div>
                                <ul class="space-y-2 pt-0.5">
                                    <li class="flex items-start gap-2.5 text-xs text-white/90">
                                        <div class="w-4 h-4 rounded-full bg-emerald-500/20 text-emerald-400 flex items-center justify-center shrink-0 mt-0.5 border border-emerald-500/30">
                                            <svg class="h-2.5 w-2.5 stroke-[3]" fill="none" height="24" stroke="currentColor" stroke-linecap="round" stroke-linejoin="round" stroke-width="2" viewBox="0 0 24 24" width="24" xmlns="http://www.w3.org/2000/svg"><path d="M20 6 9 17l-5-5"/></svg>
                                        </div>
                                        <span class="leading-snug font-medium">Capture leads from 16+ sources in a unified CRM</span>
                                    </li>
                                    <li class="flex items-start gap-2.5 text-xs text-white/90">
                                        <div class="w-4 h-4 rounded-full bg-emerald-500/20 text-emerald-400 flex items-center justify-center shrink-0 mt-0.5 border border-emerald-500/30">
                                            <svg class="h-2.5 w-2.5 stroke-[3]" fill="none" height="24" stroke="currentColor" stroke-linecap="round" stroke-linejoin="round" stroke-width="2" viewBox="0 0 24 24" width="24" xmlns="http://www.w3.org/2000/svg"><path d="M20 6 9 17l-5-5"/></svg>
                                        </div>
                                        <span class="leading-snug font-medium">Auto capture and assign leads within 2 seconds</span>
                                    </li>
                                    <li class="flex items-start gap-2.5 text-xs text-white/90">
                                        <div class="w-4 h-4 rounded-full bg-emerald-500/20 text-emerald-400 flex items-center justify-center shrink-0 mt-0.5 border border-emerald-500/30">
                                            <svg class="h-2.5 w-2.5 stroke-[3]" fill="none" height="24" stroke="currentColor" stroke-linecap="round" stroke-linejoin="round" stroke-width="2" viewBox="0 0 24 24" width="24" xmlns="http://www.w3.org/2000/svg"><path d="M20 6 9 17l-5-5"/></svg>
                                        </div>
                                        <span class="leading-snug font-medium">Keep all your Meta, Google, Website, WhatsApp and partner leads organised</span>
                                    </li>
                                </ul>
                            </div>
                        </div>
                        <div class="pt-2.5 -mx-4 -mb-4 sm:-mx-5 sm:-mb-5 lg:-mx-6 lg:-mb-6 p-3 sm:p-4 bg-gradient-to-r from-primary/40 via-sky-500/20 to-transparent border-t border-white/10 flex items-center gap-3 rounded-b-2xl">
                            <div class="text-2xl sm:text-3xl lg:text-4xl font-black tracking-tight text-cyan-300 font-mono shrink-0">2s</div>
                            <div class="space-y-0.5">
                                <div class="text-[9px] uppercase font-mono tracking-widest text-sky-300 font-bold">Lead capture in under 2 seconds</div>
                                <div class="text-xs font-semibold text-white/90">Lead capture in under 2 seconds</div>
                            </div>
                        </div>
                    </div>
                    <div class="lg:col-span-6 rounded-2xl bg-gradient-to-b from-[#141422] to-[#0A0A10] border border-white/10 shadow-2xl p-4 sm:p-5 lg:p-6 flex flex-col justify-between overflow-hidden relative space-y-3">
                        <div aria-hidden="true" class="absolute right-0 top-0 w-64 h-64 bg-cyan-500/10 blur-[80px] rounded-full pointer-events-none"></div>
                        <div class="space-y-3 relative z-10">
                            <div class="flex items-center justify-between pb-2.5 border-b border-white/10">
                                <div class="flex items-center gap-1.5">
                                    <span class="w-2 h-2 rounded-full bg-rose-500"></span>
                                    <span class="w-2 h-2 rounded-full bg-amber-400"></span>
                                    <span class="w-2 h-2 rounded-full bg-emerald-400"></span>
                                </div>
                                <div class="text-[10px] font-mono font-bold tracking-widest text-white/70 truncate max-w-[170px] sm:max-w-none text-center">LEAD CAPTURE · LIVE FEED</div>
                                <div class="inline-flex items-center gap-1 px-2 py-0.5 rounded-full bg-emerald-500/15 text-emerald-400 border border-emerald-500/30 text-[9px] font-bold font-mono shrink-0">
                                    <span class="w-1.5 h-1.5 rounded-full bg-emerald-400 animate-ping"></span>LIVE</div>
                            </div><div class="relative pl-4 sm:pl-5 space-y-1.5 sm:space-y-2 pt-0.5"><div class="absolute left-2 top-2.5 bottom-2.5 w-[2px] bg-gradient-to-b from-sky-400/50 via-emerald-400/40 to-white/10"></div><div class="workflow-feed-item relative p-2 sm:p-2.5 rounded-xl border transition-all bg-white/10 border-white/20 shadow-md shadow-black/40"><span class="absolute -left-[15px] sm:-left-[17px] top-3 w-2 h-2 rounded-full ring-4 ring-[#141422] bg-sky-400 shadow-[0_0_8px_rgba(56,189,248,0.6)]"></span>
                                    <div class="flex items-center justify-between gap-2">
                                        <span class="text-xs font-bold text-white tracking-tight">New lead from Facebook Ads</span>
                                        <span class="text-[9px] font-mono text-white/50 shrink-0">11:13 AM</span>
                                    </div>
                                    <p class="text-[10px] text-[#A0A0B0] mt-0.5 leading-relaxed">Auto-assigned to Karan Mehta</p>
                                </div><div class="workflow-feed-item relative p-2 sm:p-2.5 rounded-xl border transition-all bg-white/5 border-white/8 hover:bg-white/8"><span class="absolute -left-[15px] sm:-left-[17px] top-3 w-2 h-2 rounded-full ring-4 ring-[#141422] bg-emerald-400 shadow-[0_0_8px_rgba(52,211,153,0.6)]"></span>
                                    <div class="flex items-center justify-between gap-2">
                                        <span class="text-xs font-bold text-white tracking-tight">New lead from WhatsApp</span>
                                        <span class="text-[9px] font-mono text-white/50 shrink-0">11:12 AM</span>
                                    </div>
                                    <p class="text-[10px] text-[#A0A0B0] mt-0.5 leading-relaxed">Auto-assigned to Priya Nair</p>
                                </div><div class="workflow-feed-item relative p-2 sm:p-2.5 rounded-xl border transition-all bg-white/5 border-white/8 hover:bg-white/8"><span class="absolute -left-[15px] sm:-left-[17px] top-3 w-2 h-2 rounded-full ring-4 ring-[#141422] bg-amber-400 shadow-[0_0_8px_rgba(251,191,36,0.6)]"></span>
                                    <div class="flex items-center justify-between gap-2">
                                        <span class="text-xs font-bold text-white tracking-tight">Website form submission</span>
                                        <span class="text-[9px] font-mono text-white/50 shrink-0">11:11 AM</span>
                                    </div>
                                    <p class="text-[10px] text-[#A0A0B0] mt-0.5 leading-relaxed">Assigned to Sales Team</p>
                                </div><div class="workflow-feed-item relative p-2 sm:p-2.5 rounded-xl border transition-all bg-white/5 border-white/8 hover:bg-white/8"><span class="absolute -left-[15px] sm:-left-[17px] top-3 w-2 h-2 rounded-full ring-4 ring-[#141422] bg-sky-400 shadow-[0_0_8px_rgba(56,189,248,0.6)]"></span>
                                    <div class="flex items-center justify-between gap-2">
                                        <span class="text-xs font-bold text-white tracking-tight">New lead from Google Ads</span>
                                        <span class="text-[9px] font-mono text-white/50 shrink-0">11:10 AM</span>
                                    </div>
                                    <p class="text-[10px] text-[#A0A0B0] mt-0.5 leading-relaxed">Auto-assigned to Rohit Sharma</p>
                                </div></div></div>
                        <div class="pt-2.5 mt-1 border-t border-white/10 flex items-center justify-between text-[9.5px] text-white/50 font-mono">
                            <span class="flex items-center gap-1.5">
                                <span class="w-1.5 h-1.5 rounded-full bg-emerald-400 animate-pulse"></span>Meta, Google, Website, WhatsApp and more</span>
                            <span>Latency: ~140ms</span>
                        </div>
                    </div>
                </div><div aria-labelledby="workflow-tab-lead-automation" class="workflow-panel grid lg:grid-cols-12 gap-5 lg:gap-6 items-stretch" id="workflow-panel-lead-automation" role="tabpanel" tabindex="0" data-ws-workflow-panel="1" hidden>
                    <div class="lg:col-span-6 rounded-2xl bg-gradient-to-b from-[#141422] to-[#0E0E18] border border-white/10 shadow-2xl p-4 sm:p-5 lg:p-6 flex flex-col justify-between space-y-4 relative overflow-hidden">
                        <div class="absolute left-0 top-5 bottom-5 w-1 bg-gradient-to-b from-[#F0604A] via-[#F0604A]/50 to-transparent rounded-r"></div>
                        <div class="space-y-3 relative z-10 pl-2">
                            <div class="flex items-center gap-2 flex-wrap">
                                <span class="inline-flex items-center gap-1 font-mono text-[10px] font-extrabold uppercase tracking-widest text-[#FF9A7D] bg-rose-500/15 border border-rose-500/30 px-2 py-0.5 rounded">
                                    <svg class="h-3 w-3" fill="none" height="24" stroke="currentColor" stroke-linecap="round" stroke-linejoin="round" stroke-width="2" viewBox="0 0 24 24" width="24" xmlns="http://www.w3.org/2000/svg"><path d="m21.73 18-8-14a2 2 0 0 0-3.48 0l-8 14A2 2 0 0 0 4 21h16a2 2 0 0 0 1.73-3"/><path d="M12 9v4"/><path d="M12 17h.01"/></svg>Lead automation</span>
                                <span class="text-[10.5px] text-white/40 font-mono">· Fast responses. Less manual work.</span>
                            </div>
                            <h3 class="text-base sm:text-lg lg:text-xl font-heading font-extrabold text-white leading-snug">Let automation handle the first response.</h3>
                            <p class="text-xs text-[#B0B2C2] leading-relaxed">Answer new enquiries on WhatsApp and email, ask the AI assistant about your leads and help your team focus on the ones ready to buy.</p>
                            <div class="grid gap-3 my-6 ws-cols-3">
                                <div class="flex min-w-0 flex-col sm:flex-row items-center sm:items-center text-center sm:text-left gap-2 sm:gap-2.5 min-h-[76px] p-2 sm:p-3 rounded-[12px] border border-[#008fda] bg-gradient-to-r from-[#08253c] to-[#091526]">
                                    <div class="w-8 h-8 sm:w-9 sm:h-9 shrink-0 flex items-center justify-center rounded-[9px] text-lg sm:text-xl bg-[#0877bd55] text-[#7ce2ff]"><x-icon name="whatsapp" /></div>
                                    <div class="min-w-0 w-full"><strong class="block text-sm sm:text-lg font-extrabold leading-tight tracking-tight break-words">WhatsApp</strong><small class="block mt-0.5 text-[9px] sm:text-[11px] leading-tight break-words text-[#a9e8ff]">Automated replies</small></div>
                                </div>
                                <div class="flex min-w-0 flex-col sm:flex-row items-center sm:items-center text-center sm:text-left gap-2 sm:gap-2.5 min-h-[76px] p-2 sm:p-3 rounded-[12px] border border-[#008fda] bg-gradient-to-r from-[#08253c] to-[#091526]">
                                    <div class="w-8 h-8 sm:w-9 sm:h-9 shrink-0 flex items-center justify-center rounded-[9px] text-lg sm:text-xl bg-[#0877bd55] text-[#7ce2ff]"><x-icon name="mail" /></div>
                                    <div class="min-w-0 w-full"><strong class="block text-sm sm:text-lg font-extrabold leading-tight tracking-tight break-words">Email</strong><small class="block mt-0.5 text-[9px] sm:text-[11px] leading-tight break-words text-[#a9e8ff]">Quotations and updates</small></div>
                                </div>
                                <div class="flex min-w-0 flex-col sm:flex-row items-center sm:items-center text-center sm:text-left gap-2 sm:gap-2.5 min-h-[76px] p-2 sm:p-3 rounded-[12px] border border-[#008fda] bg-gradient-to-r from-[#08253c] to-[#091526]">
                                    <div class="w-8 h-8 sm:w-9 sm:h-9 shrink-0 flex items-center justify-center rounded-[9px] text-lg sm:text-xl bg-[#0877bd55] text-[#7ce2ff]"><x-icon name="phone" /></div>
                                    <div class="min-w-0 w-full"><strong class="block text-sm sm:text-lg font-extrabold leading-tight tracking-tight break-words">AI Assistant</strong><small class="block mt-0.5 text-[9px] sm:text-[11px] leading-tight break-words text-[#a9e8ff]">Answers about leads</small></div>
                                </div>
                            </div>
                            <div class="pt-2.5 border-t border-white/10 space-y-2">
                                <div class="flex items-center gap-2">
                                    <span class="h-px flex-1 bg-gradient-to-r from-emerald-500/30 to-transparent"></span>
                                    <span class="inline-flex items-center gap-1.5 text-[10px] font-mono font-bold tracking-widest text-emerald-400 uppercase bg-emerald-500/10 px-2 py-0.5 rounded border border-emerald-500/20">
                                        <svg class="h-3 w-3" fill="none" height="24" stroke="currentColor" stroke-linecap="round" stroke-linejoin="round" stroke-width="2" viewBox="0 0 24 24" width="24" xmlns="http://www.w3.org/2000/svg"><path d="M20 13c0 5-3.5 7.5-7.66 8.95a1 1 0 0 1-.67-.01C7.5 20.5 4 18 4 13V6a1 1 0 0 1 1-1c2 0 4.5-1.2 6.24-2.72a1.17 1.17 0 0 1 1.52 0C14.51 3.81 17 5 19 5a1 1 0 0 1 1 1z"/><path d="m9 12 2 2 4-4"/></svg>The {{ $brand }} Fix</span>
                                    <span class="h-px flex-1 bg-gradient-l from-emerald-500/30 to-transparent"></span>
                                </div>
                                <ul class="space-y-2 pt-0.5">
                                    <li class="flex items-start gap-2.5 text-xs text-white/90">
                                        <div class="w-4 h-4 rounded-full bg-emerald-500/20 text-emerald-400 flex items-center justify-center shrink-0 mt-0.5 border border-emerald-500/30">
                                            <svg class="h-2.5 w-2.5 stroke-[3]" fill="none" height="24" stroke="currentColor" stroke-linecap="round" stroke-linejoin="round" stroke-width="2" viewBox="0 0 24 24" width="24" xmlns="http://www.w3.org/2000/svg"><path d="M20 6 9 17l-5-5"/></svg>
                                        </div>
                                        <span class="leading-snug font-medium">Send WhatsApp messages when a new lead arrives</span>
                                    </li>
                                    <li class="flex items-start gap-2.5 text-xs text-white/90">
                                        <div class="w-4 h-4 rounded-full bg-emerald-500/20 text-emerald-400 flex items-center justify-center shrink-0 mt-0.5 border border-emerald-500/30">
                                            <svg class="h-2.5 w-2.5 stroke-[3]" fill="none" height="24" stroke="currentColor" stroke-linecap="round" stroke-linejoin="round" stroke-width="2" viewBox="0 0 24 24" width="24" xmlns="http://www.w3.org/2000/svg"><path d="M20 6 9 17l-5-5"/></svg>
                                        </div>
                                        <span class="leading-snug font-medium">Send quotations by email from the same screen</span>
                                    </li>
                                    <li class="flex items-start gap-2.5 text-xs text-white/90">
                                        <div class="w-4 h-4 rounded-full bg-emerald-500/20 text-emerald-400 flex items-center justify-center shrink-0 mt-0.5 border border-emerald-500/30">
                                            <svg class="h-2.5 w-2.5 stroke-[3]" fill="none" height="24" stroke="currentColor" stroke-linecap="round" stroke-linejoin="round" stroke-width="2" viewBox="0 0 24 24" width="24" xmlns="http://www.w3.org/2000/svg"><path d="M20 6 9 17l-5-5"/></svg>
                                        </div>
                                        <span class="leading-snug font-medium">Ask the AI assistant which leads need attention first</span>
                                    </li>
                                </ul>
                            </div>
                        </div>
                        <div class="pt-2.5 -mx-4 -mb-4 sm:-mx-5 sm:-mb-5 lg:-mx-6 lg:-mb-6 p-3 sm:p-4 bg-gradient-to-r from-primary/40 via-sky-500/20 to-transparent border-t border-white/10 flex items-center gap-3 rounded-b-2xl">
                            <div class="text-2xl sm:text-3xl lg:text-4xl font-black tracking-tight text-cyan-300 font-mono shrink-0">3-in-1</div>
                            <div class="space-y-0.5">
                                <div class="text-[9px] uppercase font-mono tracking-widest text-sky-300 font-bold">WhatsApp, email and AI assistant in one place</div>
                                <div class="text-xs font-semibold text-white/90">WhatsApp, email and AI assistant in one place</div>
                            </div>
                        </div>
                    </div>
                    <div class="lg:col-span-6 rounded-2xl bg-gradient-to-b from-[#141422] to-[#0A0A10] border border-white/10 shadow-2xl p-4 sm:p-5 lg:p-6 flex flex-col justify-between overflow-hidden relative space-y-3">
                        <div aria-hidden="true" class="absolute right-0 top-0 w-64 h-64 bg-cyan-500/10 blur-[80px] rounded-full pointer-events-none"></div>
                        <div class="space-y-3 relative z-10">
                            <div class="flex items-center justify-between pb-2.5 border-b border-white/10">
                                <div class="flex items-center gap-1.5">
                                    <span class="w-2 h-2 rounded-full bg-rose-500"></span>
                                    <span class="w-2 h-2 rounded-full bg-amber-400"></span>
                                    <span class="w-2 h-2 rounded-full bg-emerald-400"></span>
                                </div>
                                <div class="text-[10px] font-mono font-bold tracking-widest text-white/70 truncate max-w-[170px] sm:max-w-none text-center">LEAD AUTOMATION · LIVE WORKFLOW</div>
                                <div class="inline-flex items-center gap-1 px-2 py-0.5 rounded-full bg-emerald-500/15 text-emerald-400 border border-emerald-500/30 text-[9px] font-bold font-mono shrink-0">
                                    <span class="w-1.5 h-1.5 rounded-full bg-emerald-400 animate-ping"></span>LIVE</div>
                            </div><div class="relative pl-4 sm:pl-5 space-y-1.5 sm:space-y-2 pt-0.5"><div class="absolute left-2 top-2.5 bottom-2.5 w-[2px] bg-gradient-to-b from-sky-400/50 via-emerald-400/40 to-white/10"></div><div class="workflow-feed-item relative p-2 sm:p-2.5 rounded-xl border transition-all bg-white/10 border-white/20 shadow-md shadow-black/40"><span class="absolute -left-[15px] sm:-left-[17px] top-3 w-2 h-2 rounded-full ring-4 ring-[#141422] bg-emerald-400 shadow-[0_0_8px_rgba(52,211,153,0.6)]"></span>
                                    <div class="flex items-center justify-between gap-2">
                                        <span class="text-xs font-bold text-white tracking-tight">WhatsApp message triggered</span>
                                        <span class="text-[9px] font-mono text-white/50 shrink-0">11:13 AM</span>
                                    </div>
                                    <p class="text-[10px] text-[#A0A0B0] mt-0.5 leading-relaxed">New lead · First response sent</p>
                                </div><div class="workflow-feed-item relative p-2 sm:p-2.5 rounded-xl border transition-all bg-white/5 border-white/8 hover:bg-white/8"><span class="absolute -left-[15px] sm:-left-[17px] top-3 w-2 h-2 rounded-full ring-4 ring-[#141422] bg-sky-400 shadow-[0_0_8px_rgba(56,189,248,0.6)]"></span>
                                    <div class="flex items-center justify-between gap-2">
                                        <span class="text-xs font-bold text-white tracking-tight">Quotation sent by email</span>
                                        <span class="text-[9px] font-mono text-white/50 shrink-0">11:12 AM</span>
                                    </div>
                                    <p class="text-[10px] text-[#A0A0B0] mt-0.5 leading-relaxed">Client opened the quotation</p>
                                </div><div class="workflow-feed-item relative p-2 sm:p-2.5 rounded-xl border transition-all bg-white/5 border-white/8 hover:bg-white/8"><span class="absolute -left-[15px] sm:-left-[17px] top-3 w-2 h-2 rounded-full ring-4 ring-[#141422] bg-amber-400 shadow-[0_0_8px_rgba(251,191,36,0.6)]"></span>
                                    <div class="flex items-center justify-between gap-2">
                                        <span class="text-xs font-bold text-white tracking-tight">AI assistant asked</span>
                                        <span class="text-[9px] font-mono text-white/50 shrink-0">11:11 AM</span>
                                    </div>
                                    <p class="text-[10px] text-[#A0A0B0] mt-0.5 leading-relaxed">Which leads need a call today?</p>
                                </div><div class="workflow-feed-item relative p-2 sm:p-2.5 rounded-xl border transition-all bg-white/5 border-white/8 hover:bg-white/8"><span class="absolute -left-[15px] sm:-left-[17px] top-3 w-2 h-2 rounded-full ring-4 ring-[#141422] bg-emerald-400 shadow-[0_0_8px_rgba(52,211,153,0.6)]"></span>
                                    <div class="flex items-center justify-between gap-2">
                                        <span class="text-xs font-bold text-white tracking-tight">High-intent lead identified</span>
                                        <span class="text-[9px] font-mono text-white/50 shrink-0">11:10 AM</span>
                                    </div>
                                    <p class="text-[10px] text-[#A0A0B0] mt-0.5 leading-relaxed">Ready for sales team review</p>
                                </div></div></div>
                        <div class="pt-2.5 mt-1 border-t border-white/10 flex items-center justify-between text-[9.5px] text-white/50 font-mono">
                            <span class="flex items-center gap-1.5">
                                <span class="w-1.5 h-1.5 rounded-full bg-emerald-400 animate-pulse"></span>WhatsApp · Email · AI assistant</span>
                            <span>Workflow: active</span>
                        </div>
                    </div>
                </div><div aria-labelledby="workflow-tab-follow-up-sla" class="workflow-panel grid lg:grid-cols-12 gap-5 lg:gap-6 items-stretch" id="workflow-panel-follow-up-sla" role="tabpanel" tabindex="0" data-ws-workflow-panel="2" hidden>
                    <div class="lg:col-span-6 rounded-2xl bg-gradient-to-b from-[#141422] to-[#0E0E18] border border-white/10 shadow-2xl p-4 sm:p-5 lg:p-6 flex flex-col justify-between space-y-4 relative overflow-hidden">
                        <div class="absolute left-0 top-5 bottom-5 w-1 bg-gradient-to-b from-[#F0604A] via-[#F0604A]/50 to-transparent rounded-r"></div>
                        <div class="space-y-3 relative z-10 pl-2">
                            <div class="flex items-center gap-2 flex-wrap">
                                <span class="inline-flex items-center gap-1 font-mono text-[10px] font-extrabold uppercase tracking-widest text-[#FF9A7D] bg-rose-500/15 border border-rose-500/30 px-2 py-0.5 rounded">
                                    <svg class="h-3 w-3" fill="none" height="24" stroke="currentColor" stroke-linecap="round" stroke-linejoin="round" stroke-width="2" viewBox="0 0 24 24" width="24" xmlns="http://www.w3.org/2000/svg"><path d="m21.73 18-8-14a2 2 0 0 0-3.48 0l-8 14A2 2 0 0 0 4 21h16a2 2 0 0 0 1.73-3"/><path d="M12 9v4"/><path d="M12 17h.01"/></svg>Follow-up SLA</span>
                                <span class="text-[10.5px] text-white/40 font-mono">· Follow-ups can easily get missed</span>
                            </div>
                            <h3 class="text-base sm:text-lg lg:text-xl font-heading font-extrabold text-white leading-snug">Keep every follow-up on track.</h3>
                            <p class="text-xs text-[#B0B2C2] leading-relaxed">Give every lead a clear next step. Keep calls, messages, reminders and pending tasks visible so prospects do not get forgotten.</p>
                            <div class="grid gap-3 my-6 ws-cols-2">
                                <div class="flex min-w-0 flex-col sm:flex-row items-center sm:items-center text-center sm:text-left gap-2 sm:gap-2.5 min-h-[76px] p-2 sm:p-3 rounded-[12px] border border-[#008fda] bg-gradient-to-r from-[#08253c] to-[#091526]">
                                    <div class="w-8 h-8 sm:w-9 sm:h-9 shrink-0 flex items-center justify-center rounded-[9px] text-lg sm:text-xl bg-[#0877bd55] text-[#7ce2ff]"><x-icon name="bell" /></div>
                                    <div class="min-w-0 w-full"><strong class="block text-sm sm:text-lg font-extrabold leading-tight tracking-tight break-words">Reminders</strong><small class="block mt-0.5 text-[9px] sm:text-[11px] leading-tight break-words text-[#a9e8ff]">Due-date alerts</small></div>
                                </div>
                                <div class="flex min-w-0 flex-col sm:flex-row items-center sm:items-center text-center sm:text-left gap-2 sm:gap-2.5 min-h-[76px] p-2 sm:p-3 rounded-[12px] border border-[#8c38ff] bg-gradient-to-r from-[#21103d] to-[#111020]">
                                    <div class="w-8 h-8 sm:w-9 sm:h-9 shrink-0 flex items-center justify-center rounded-[9px] text-lg sm:text-xl bg-[#7826b955] text-[#d7a7ff]"><x-icon name="whatsapp" /></div>
                                    <div class="min-w-0 w-full"><strong class="block text-sm sm:text-lg font-extrabold leading-tight tracking-tight break-words">WhatsApp</strong><small class="block mt-0.5 text-[9px] sm:text-[11px] leading-tight break-words text-[#d3b8ff]">Follow-up messages</small></div>
                                </div>
                            </div>
                            <div class="pt-2.5 border-t border-white/10 space-y-2">
                                <div class="flex items-center gap-2">
                                    <span class="h-px flex-1 bg-gradient-to-r from-emerald-500/30 to-transparent"></span>
                                    <span class="inline-flex items-center gap-1.5 text-[10px] font-mono font-bold tracking-widest text-emerald-400 uppercase bg-emerald-500/10 px-2 py-0.5 rounded border border-emerald-500/20">
                                        <svg class="h-3 w-3" fill="none" height="24" stroke="currentColor" stroke-linecap="round" stroke-linejoin="round" stroke-width="2" viewBox="0 0 24 24" width="24" xmlns="http://www.w3.org/2000/svg"><path d="M20 13c0 5-3.5 7.5-7.66 8.95a1 1 0 0 1-.67-.01C7.5 20.5 4 18 4 13V6a1 1 0 0 1 1-1c2 0 4.5-1.2 6.24-2.72a1.17 1.17 0 0 1 1.52 0C14.51 3.81 17 5 19 5a1 1 0 0 1 1 1z"/><path d="m9 12 2 2 4-4"/></svg>The {{ $brand }} Fix</span>
                                    <span class="h-px flex-1 bg-gradient-l from-emerald-500/30 to-transparent"></span>
                                </div>
                                <ul class="space-y-2 pt-0.5">
                                    <li class="flex items-start gap-2.5 text-xs text-white/90">
                                        <div class="w-4 h-4 rounded-full bg-emerald-500/20 text-emerald-400 flex items-center justify-center shrink-0 mt-0.5 border border-emerald-500/30">
                                            <svg class="h-2.5 w-2.5 stroke-[3]" fill="none" height="24" stroke="currentColor" stroke-linecap="round" stroke-linejoin="round" stroke-width="2" viewBox="0 0 24 24" width="24" xmlns="http://www.w3.org/2000/svg"><path d="M20 6 9 17l-5-5"/></svg>
                                        </div>
                                        <span class="leading-snug font-medium">Create follow-up tasks for every active lead</span>
                                    </li>
                                    <li class="flex items-start gap-2.5 text-xs text-white/90">
                                        <div class="w-4 h-4 rounded-full bg-emerald-500/20 text-emerald-400 flex items-center justify-center shrink-0 mt-0.5 border border-emerald-500/30">
                                            <svg class="h-2.5 w-2.5 stroke-[3]" fill="none" height="24" stroke="currentColor" stroke-linecap="round" stroke-linejoin="round" stroke-width="2" viewBox="0 0 24 24" width="24" xmlns="http://www.w3.org/2000/svg"><path d="M20 6 9 17l-5-5"/></svg>
                                        </div>
                                        <span class="leading-snug font-medium">See due and overdue tasks in one place</span>
                                    </li>
                                    <li class="flex items-start gap-2.5 text-xs text-white/90">
                                        <div class="w-4 h-4 rounded-full bg-emerald-500/20 text-emerald-400 flex items-center justify-center shrink-0 mt-0.5 border border-emerald-500/30">
                                            <svg class="h-2.5 w-2.5 stroke-[3]" fill="none" height="24" stroke="currentColor" stroke-linecap="round" stroke-linejoin="round" stroke-width="2" viewBox="0 0 24 24" width="24" xmlns="http://www.w3.org/2000/svg"><path d="M20 6 9 17l-5-5"/></svg>
                                        </div>
                                        <span class="leading-snug font-medium">Keep calls, WhatsApp and email activity on the lead timeline</span>
                                    </li>
                                </ul>
                            </div>
                        </div>
                        <div class="pt-2.5 -mx-4 -mb-4 sm:-mx-5 sm:-mb-5 lg:-mx-6 lg:-mb-6 p-3 sm:p-4 bg-gradient-to-r from-primary/40 via-sky-500/20 to-transparent border-t border-white/10 flex items-center gap-3 rounded-b-2xl">
                            <div class="text-2xl sm:text-3xl lg:text-4xl font-black tracking-tight text-cyan-300 font-mono shrink-0">24/7</div>
                            <div class="space-y-0.5">
                                <div class="text-[9px] uppercase font-mono tracking-widest text-sky-300 font-bold">Know which lead needs attention next</div>
                                <div class="text-xs font-semibold text-white/90">Know which lead needs attention next</div>
                            </div>
                        </div>
                    </div>
                    <div class="lg:col-span-6 rounded-2xl bg-gradient-to-b from-[#141422] to-[#0A0A10] border border-white/10 shadow-2xl p-4 sm:p-5 lg:p-6 flex flex-col justify-between overflow-hidden relative space-y-3">
                        <div aria-hidden="true" class="absolute right-0 top-0 w-64 h-64 bg-cyan-500/10 blur-[80px] rounded-full pointer-events-none"></div>
                        <div class="space-y-3 relative z-10">
                            <div class="flex items-center justify-between pb-2.5 border-b border-white/10">
                                <div class="flex items-center gap-1.5">
                                    <span class="w-2 h-2 rounded-full bg-rose-500"></span>
                                    <span class="w-2 h-2 rounded-full bg-amber-400"></span>
                                    <span class="w-2 h-2 rounded-full bg-emerald-400"></span>
                                </div>
                                <div class="text-[10px] font-mono font-bold tracking-widest text-white/70 truncate max-w-[170px] sm:max-w-none text-center">FOLLOW-UP · TASK TIMELINE</div>
                                <div class="inline-flex items-center gap-1 px-2 py-0.5 rounded-full bg-emerald-500/15 text-emerald-400 border border-emerald-500/30 text-[9px] font-bold font-mono shrink-0">
                                    <span class="w-1.5 h-1.5 rounded-full bg-emerald-400 animate-ping"></span>LIVE</div>
                            </div><div class="relative pl-4 sm:pl-5 space-y-1.5 sm:space-y-2 pt-0.5"><div class="absolute left-2 top-2.5 bottom-2.5 w-[2px] bg-gradient-to-b from-sky-400/50 via-emerald-400/40 to-white/10"></div><div class="workflow-feed-item relative p-2 sm:p-2.5 rounded-xl border transition-all bg-white/10 border-white/20 shadow-md shadow-black/40"><span class="absolute -left-[15px] sm:-left-[17px] top-3 w-2 h-2 rounded-full ring-4 ring-[#141422] bg-sky-400 shadow-[0_0_8px_rgba(56,189,248,0.6)]"></span>
                                    <div class="flex items-center justify-between gap-2">
                                        <span class="text-xs font-bold text-white tracking-tight">Follow-up reminder scheduled</span>
                                        <span class="text-[9px] font-mono text-white/50 shrink-0">11:13 AM</span>
                                    </div>
                                    <p class="text-[10px] text-[#A0A0B0] mt-0.5 leading-relaxed">Call · Today at 11:25 AM</p>
                                </div><div class="workflow-feed-item relative p-2 sm:p-2.5 rounded-xl border transition-all bg-white/5 border-white/8 hover:bg-white/8"><span class="absolute -left-[15px] sm:-left-[17px] top-3 w-2 h-2 rounded-full ring-4 ring-[#141422] bg-emerald-400 shadow-[0_0_8px_rgba(52,211,153,0.6)]"></span>
                                    <div class="flex items-center justify-between gap-2">
                                        <span class="text-xs font-bold text-white tracking-tight">WhatsApp follow-up sent</span>
                                        <span class="text-[9px] font-mono text-white/50 shrink-0">11:12 AM</span>
                                    </div>
                                    <p class="text-[10px] text-[#A0A0B0] mt-0.5 leading-relaxed">Message delivered</p>
                                </div><div class="workflow-feed-item relative p-2 sm:p-2.5 rounded-xl border transition-all bg-white/5 border-white/8 hover:bg-white/8"><span class="absolute -left-[15px] sm:-left-[17px] top-3 w-2 h-2 rounded-full ring-4 ring-[#141422] bg-amber-400 shadow-[0_0_8px_rgba(251,191,36,0.6)]"></span>
                                    <div class="flex items-center justify-between gap-2">
                                        <span class="text-xs font-bold text-white tracking-tight">Overdue task flagged</span>
                                        <span class="text-[9px] font-mono text-white/50 shrink-0">11:11 AM</span>
                                    </div>
                                    <p class="text-[10px] text-[#A0A0B0] mt-0.5 leading-relaxed">Assigned to account executive</p>
                                </div><div class="workflow-feed-item relative p-2 sm:p-2.5 rounded-xl border transition-all bg-white/5 border-white/8 hover:bg-white/8"><span class="absolute -left-[15px] sm:-left-[17px] top-3 w-2 h-2 rounded-full ring-4 ring-[#141422] bg-sky-400 shadow-[0_0_8px_rgba(56,189,248,0.6)]"></span>
                                    <div class="flex items-center justify-between gap-2">
                                        <span class="text-xs font-bold text-white tracking-tight">Next step added</span>
                                        <span class="text-[9px] font-mono text-white/50 shrink-0">11:10 AM</span>
                                    </div>
                                    <p class="text-[10px] text-[#A0A0B0] mt-0.5 leading-relaxed">Proposal discussion · Tomorrow</p>
                                </div></div></div>
                        <div class="pt-2.5 mt-1 border-t border-white/10 flex items-center justify-between text-[9.5px] text-white/50 font-mono">
                            <span class="flex items-center gap-1.5">
                                <span class="w-1.5 h-1.5 rounded-full bg-emerald-400 animate-pulse"></span>Reminders and follow-up rules</span>
                            <span>Next task: upcoming</span>
                        </div>
                    </div>
                </div><div aria-labelledby="workflow-tab-owner-visibility" class="workflow-panel grid lg:grid-cols-12 gap-5 lg:gap-6 items-stretch" id="workflow-panel-owner-visibility" role="tabpanel" tabindex="0" data-ws-workflow-panel="3" hidden>
                    <div class="lg:col-span-6 rounded-2xl bg-gradient-to-b from-[#141422] to-[#0E0E18] border border-white/10 shadow-2xl p-4 sm:p-5 lg:p-6 flex flex-col justify-between space-y-4 relative overflow-hidden">
                        <div class="absolute left-0 top-5 bottom-5 w-1 bg-gradient-to-b from-[#F0604A] via-[#F0604A]/50 to-transparent rounded-r"></div>
                        <div class="space-y-3 relative z-10 pl-2">
                            <div class="flex items-center gap-2 flex-wrap">
                                <span class="inline-flex items-center gap-1 font-mono text-[10px] font-extrabold uppercase tracking-widest text-[#FF9A7D] bg-rose-500/15 border border-rose-500/30 px-2 py-0.5 rounded">
                                    <svg class="h-3 w-3" fill="none" height="24" stroke="currentColor" stroke-linecap="round" stroke-linejoin="round" stroke-width="2" viewBox="0 0 24 24" width="24" xmlns="http://www.w3.org/2000/svg"><path d="m21.73 18-8-14a2 2 0 0 0-3.48 0l-8 14A2 2 0 0 0 4 21h16a2 2 0 0 0 1.73-3"/><path d="M12 9v4"/><path d="M12 17h.01"/></svg>Owner visibility</span>
                                <span class="text-[10.5px] text-white/40 font-mono">· A clear view of sales performance</span>
                            </div>
                            <h3 class="text-base sm:text-lg lg:text-xl font-heading font-extrabold text-white leading-snug">Know what is happening across your sales team.</h3>
                            <p class="text-xs text-[#B0B2C2] leading-relaxed">See lead sources, team activity, pending follow-ups and pipeline progress from one owner dashboard. Spot gaps and make decisions with better visibility.</p>
                            <div class="grid gap-3 my-6 ws-cols-2">
                                <div class="flex min-w-0 flex-col sm:flex-row items-center sm:items-center text-center sm:text-left gap-2 sm:gap-2.5 min-h-[76px] p-2 sm:p-3 rounded-[12px] border border-[#008fda] bg-gradient-to-r from-[#08253c] to-[#091526]">
                                    <div class="w-8 h-8 sm:w-9 sm:h-9 shrink-0 flex items-center justify-center rounded-[9px] text-lg sm:text-xl bg-[#0877bd55] text-[#7ce2ff]"><x-icon name="filter" /></div>
                                    <div class="min-w-0 w-full"><strong class="block text-sm sm:text-lg font-extrabold leading-tight tracking-tight break-words">Lead flow</strong><small class="block mt-0.5 text-[9px] sm:text-[11px] leading-tight break-words text-[#a9e8ff]">Source overview</small></div>
                                </div>
                                <div class="flex min-w-0 flex-col sm:flex-row items-center sm:items-center text-center sm:text-left gap-2 sm:gap-2.5 min-h-[76px] p-2 sm:p-3 rounded-[12px] border border-[#8c38ff] bg-gradient-to-r from-[#21103d] to-[#111020]">
                                    <div class="w-8 h-8 sm:w-9 sm:h-9 shrink-0 flex items-center justify-center rounded-[9px] text-lg sm:text-xl bg-[#7826b955] text-[#d7a7ff]"><x-icon name="activity" /></div>
                                    <div class="min-w-0 w-full"><strong class="block text-sm sm:text-lg font-extrabold leading-tight tracking-tight break-words">Performance</strong><small class="block mt-0.5 text-[9px] sm:text-[11px] leading-tight break-words text-[#d3b8ff]">Team activity</small></div>
                                </div>
                            </div>
                            <div class="pt-2.5 border-t border-white/10 space-y-2">
                                <div class="flex items-center gap-2">
                                    <span class="h-px flex-1 bg-gradient-to-r from-emerald-500/30 to-transparent"></span>
                                    <span class="inline-flex items-center gap-1.5 text-[10px] font-mono font-bold tracking-widest text-emerald-400 uppercase bg-emerald-500/10 px-2 py-0.5 rounded border border-emerald-500/20">
                                        <svg class="h-3 w-3" fill="none" height="24" stroke="currentColor" stroke-linecap="round" stroke-linejoin="round" stroke-width="2" viewBox="0 0 24 24" width="24" xmlns="http://www.w3.org/2000/svg"><path d="M20 13c0 5-3.5 7.5-7.66 8.95a1 1 0 0 1-.67-.01C7.5 20.5 4 18 4 13V6a1 1 0 0 1 1-1c2 0 4.5-1.2 6.24-2.72a1.17 1.17 0 0 1 1.52 0C14.51 3.81 17 5 19 5a1 1 0 0 1 1 1z"/><path d="m9 12 2 2 4-4"/></svg>The {{ $brand }} Fix</span>
                                    <span class="h-px flex-1 bg-gradient-l from-emerald-500/30 to-transparent"></span>
                                </div>
                                <ul class="space-y-2 pt-0.5">
                                    <li class="flex items-start gap-2.5 text-xs text-white/90">
                                        <div class="w-4 h-4 rounded-full bg-emerald-500/20 text-emerald-400 flex items-center justify-center shrink-0 mt-0.5 border border-emerald-500/30">
                                            <svg class="h-2.5 w-2.5 stroke-[3]" fill="none" height="24" stroke="currentColor" stroke-linecap="round" stroke-linejoin="round" stroke-width="2" viewBox="0 0 24 24" width="24" xmlns="http://www.w3.org/2000/svg"><path d="M20 6 9 17l-5-5"/></svg>
                                        </div>
                                        <span class="leading-snug font-medium">View lead volume and status across sources</span>
                                    </li>
                                    <li class="flex items-start gap-2.5 text-xs text-white/90">
                                        <div class="w-4 h-4 rounded-full bg-emerald-500/20 text-emerald-400 flex items-center justify-center shrink-0 mt-0.5 border border-emerald-500/30">
                                            <svg class="h-2.5 w-2.5 stroke-[3]" fill="none" height="24" stroke="currentColor" stroke-linecap="round" stroke-linejoin="round" stroke-width="2" viewBox="0 0 24 24" width="24" xmlns="http://www.w3.org/2000/svg"><path d="M20 6 9 17l-5-5"/></svg>
                                        </div>
                                        <span class="leading-snug font-medium">Monitor team activity and pending follow-ups</span>
                                    </li>
                                    <li class="flex items-start gap-2.5 text-xs text-white/90">
                                        <div class="w-4 h-4 rounded-full bg-emerald-500/20 text-emerald-400 flex items-center justify-center shrink-0 mt-0.5 border border-emerald-500/30">
                                            <svg class="h-2.5 w-2.5 stroke-[3]" fill="none" height="24" stroke="currentColor" stroke-linecap="round" stroke-linejoin="round" stroke-width="2" viewBox="0 0 24 24" width="24" xmlns="http://www.w3.org/2000/svg"><path d="M20 6 9 17l-5-5"/></svg>
                                        </div>
                                        <span class="leading-snug font-medium">Track pipeline movement and conversion trends</span>
                                    </li>
                                </ul>
                            </div>
                        </div>
                        <div class="pt-2.5 -mx-4 -mb-4 sm:-mx-5 sm:-mb-5 lg:-mx-6 lg:-mb-6 p-3 sm:p-4 bg-gradient-to-r from-primary/40 via-sky-500/20 to-transparent border-t border-white/10 flex items-center gap-3 rounded-b-2xl">
                            <div class="text-2xl sm:text-3xl lg:text-4xl font-black tracking-tight text-cyan-300 font-mono shrink-0">360°</div>
                            <div class="space-y-0.5">
                                <div class="text-[9px] uppercase font-mono tracking-widest text-sky-300 font-bold">A clearer view of the complete sales pipeline</div>
                                <div class="text-xs font-semibold text-white/90">A clearer view of the complete sales pipeline</div>
                            </div>
                        </div>
                    </div>
                    <div class="lg:col-span-6 rounded-2xl bg-gradient-to-b from-[#141422] to-[#0A0A10] border border-white/10 shadow-2xl p-4 sm:p-5 lg:p-6 flex flex-col justify-between overflow-hidden relative space-y-3">
                        <div aria-hidden="true" class="absolute right-0 top-0 w-64 h-64 bg-cyan-500/10 blur-[80px] rounded-full pointer-events-none"></div>
                        <div class="space-y-3 relative z-10">
                            <div class="flex items-center justify-between pb-2.5 border-b border-white/10">
                                <div class="flex items-center gap-1.5">
                                    <span class="w-2 h-2 rounded-full bg-rose-500"></span>
                                    <span class="w-2 h-2 rounded-full bg-amber-400"></span>
                                    <span class="w-2 h-2 rounded-full bg-emerald-400"></span>
                                </div>
                                <div class="text-[10px] font-mono font-bold tracking-widest text-white/70 truncate max-w-[170px] sm:max-w-none text-center">OWNER DASHBOARD · LIVE VIEW</div>
                                <div class="inline-flex items-center gap-1 px-2 py-0.5 rounded-full bg-emerald-500/15 text-emerald-400 border border-emerald-500/30 text-[9px] font-bold font-mono shrink-0">
                                    <span class="w-1.5 h-1.5 rounded-full bg-emerald-400 animate-ping"></span>LIVE</div>
                            </div><div class="relative pl-4 sm:pl-5 space-y-1.5 sm:space-y-2 pt-0.5"><div class="absolute left-2 top-2.5 bottom-2.5 w-[2px] bg-gradient-to-b from-sky-400/50 via-emerald-400/40 to-white/10"></div><div class="workflow-feed-item relative p-2 sm:p-2.5 rounded-xl border transition-all bg-white/10 border-white/20 shadow-md shadow-black/40"><span class="absolute -left-[15px] sm:-left-[17px] top-3 w-2 h-2 rounded-full ring-4 ring-[#141422] bg-sky-400 shadow-[0_0_8px_rgba(56,189,248,0.6)]"></span>
                                    <div class="flex items-center justify-between gap-2">
                                        <span class="text-xs font-bold text-white tracking-tight">New leads today</span>
                                        <span class="text-[9px] font-mono text-white/50 shrink-0">11:13 AM</span>
                                    </div>
                                    <p class="text-[10px] text-[#A0A0B0] mt-0.5 leading-relaxed">Lead volume across 4 sources</p>
                                </div><div class="workflow-feed-item relative p-2 sm:p-2.5 rounded-xl border transition-all bg-white/5 border-white/8 hover:bg-white/8"><span class="absolute -left-[15px] sm:-left-[17px] top-3 w-2 h-2 rounded-full ring-4 ring-[#141422] bg-amber-400 shadow-[0_0_8px_rgba(251,191,36,0.6)]"></span>
                                    <div class="flex items-center justify-between gap-2">
                                        <span class="text-xs font-bold text-white tracking-tight">Follow-ups due</span>
                                        <span class="text-[9px] font-mono text-white/50 shrink-0">11:12 AM</span>
                                    </div>
                                    <p class="text-[10px] text-[#A0A0B0] mt-0.5 leading-relaxed">Pending tasks for sales team</p>
                                </div><div class="workflow-feed-item relative p-2 sm:p-2.5 rounded-xl border transition-all bg-white/5 border-white/8 hover:bg-white/8"><span class="absolute -left-[15px] sm:-left-[17px] top-3 w-2 h-2 rounded-full ring-4 ring-[#141422] bg-emerald-400 shadow-[0_0_8px_rgba(52,211,153,0.6)]"></span>
                                    <div class="flex items-center justify-between gap-2">
                                        <span class="text-xs font-bold text-white tracking-tight">Team response activity</span>
                                        <span class="text-[9px] font-mono text-white/50 shrink-0">11:11 AM</span>
                                    </div>
                                    <p class="text-[10px] text-[#A0A0B0] mt-0.5 leading-relaxed">Today's sales activity overview</p>
                                </div><div class="workflow-feed-item relative p-2 sm:p-2.5 rounded-xl border transition-all bg-white/5 border-white/8 hover:bg-white/8"><span class="absolute -left-[15px] sm:-left-[17px] top-3 w-2 h-2 rounded-full ring-4 ring-[#141422] bg-sky-400 shadow-[0_0_8px_rgba(56,189,248,0.6)]"></span>
                                    <div class="flex items-center justify-between gap-2">
                                        <span class="text-xs font-bold text-white tracking-tight">Pipeline updated</span>
                                        <span class="text-[9px] font-mono text-white/50 shrink-0">11:10 AM</span>
                                    </div>
                                    <p class="text-[10px] text-[#A0A0B0] mt-0.5 leading-relaxed">Latest lead status changes</p>
                                </div></div></div>
                        <div class="pt-2.5 mt-1 border-t border-white/10 flex items-center justify-between text-[9.5px] text-white/50 font-mono">
                            <span class="flex items-center gap-1.5">
                                <span class="w-1.5 h-1.5 rounded-full bg-emerald-400 animate-pulse"></span>Sales analytics and team activity</span>
                            <span>Dashboard: synced</span>
                        </div>
                    </div>
                </div></div></div>
    </section></div>
