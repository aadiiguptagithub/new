{{-- Site footer: pages, software, contact details and the legal links saved in SaaS Admin. --}}
<footer class="relative overflow-hidden bg-gradient-to-b from-[#070817] via-[#080B20] to-[#101A45] text-slate-400 border-t border-white/10 py-12 sm:py-16 px-4 sm:px-6 text-xs"><div class="absolute inset-0 pointer-events-none opacity-[0.08] ws-grid-lines" aria-hidden="true"></div><div class="absolute left-1/2 bottom-[100px] -translate-x-1/2 pointer-events-none select-none whitespace-nowrap" aria-hidden="true"><span class="font-heading font-extrabold text-[70px] sm:text-[100px] lg:text-[125px] leading-none tracking-[-0.05em] text-white/[0.045]">{{ $brand }}</span></div><div class="relative z-10 max-w-7xl mx-auto space-y-10 sm:space-y-12">
        <div class="grid grid-cols-1 gap-8 ws-foot-cols">
            <div class="space-y-4">
                <div class="flex items-center gap-2.5">
                    <div class="relative w-8 h-8 rounded-lg overflow-hidden border border-cyan-400/30 shadow-md shadow-cyan-500/20 shrink-0"><img src="{{ $site['logo_url'] }}" alt="" class="w-full h-full object-cover ws-logo-img" loading="lazy" decoding="async"></div>
                    <span class="font-heading font-extrabold text-sm text-white tracking-tight">{{ $brand }}<span class="text-cyan-400 font-normal"></span></span>
                </div>
                <p class="text-[11px] text-slate-400 leading-relaxed max-w-sm">{{ $site['footer_note'] }}</p>
                <div class="text-[11px] text-slate-500 space-y-1">
@foreach($site['address_lines'] as $line)
<div>{{ $line }}</div>
@endforeach
@if($site['mailto_url'])
<div><a href="{{ $site['mailto_url'] }}">{{ $site['email'] }}</a></div>
@endif
</div>
            </div>
<div class="space-y-3">
    <div class="font-heading font-bold text-xs uppercase tracking-wider text-white">Resources</div>
    <ul class="space-y-2 text-[11px]">
        <li><a class="hover:text-white transition-colors" href="{{ $site['urls']['pricing'] }}">Pricing</a></li>
        <li><a class="hover:text-white transition-colors" href="{{ $site['urls']['integrations'] }}">Integrations</a></li>
        <li><a class="hover:text-white transition-colors" href="{{ $site['urls']['features'] }}">Features</a></li>
    </ul>
</div>
<div class="space-y-3">
    <div class="font-heading font-bold text-xs uppercase tracking-wider text-white">Solutions</div>
    <ul class="space-y-2 text-[11px]">
@forelse($site['software'] as $software)
        <li><a class="hover:text-white transition-colors" href="{{ $software['url'] }}">{{ $software['name'] }}</a>@if($software['soon']) <span class="sw-foot-soon">Soon</span>@endif</li>
@empty
        <li><a class="hover:text-white transition-colors" href="{{ $site['urls']['software'] }}">Software</a></li>
@endforelse
    </ul>
</div>
<div class="space-y-3">
    <div class="font-heading font-bold text-xs uppercase tracking-wider text-white">Company</div>
    <ul class="space-y-2 text-[11px]">
        <li><a class="hover:text-white transition-colors" href="#contact" data-ws-contact>Contact Us</a></li>
@if($site['tel_url'])
        <li><a class="hover:text-white transition-colors" href="{{ $site['tel_url'] }}">{{ $site['phone'] }}</a></li>
@endif
        <li><a class="hover:text-white transition-colors" href="{{ $site['urls']['sign-in'] }}">Sign In</a></li>
    </ul>
</div>
@if($site['legal_links'] !== [])
<div class="space-y-3">
    <div class="font-heading font-bold text-xs uppercase tracking-wider text-white">Legal &amp; Help</div>
    <ul class="space-y-2 text-[11px]">
@foreach($site['legal_links'] as $legal)
        <li><a class="hover:text-white transition-colors" href="{{ $legal['url'] }}" target="_blank" rel="noopener noreferrer">{{ $legal['label'] }}</a></li>
@endforeach
    </ul>
</div>
@endif
</div>
        <div class="border-t border-white/10 pt-6 flex flex-col sm:flex-row items-center justify-between gap-4 text-[11px] text-slate-500 text-center sm:text-left">
            <div>© {{ date('Y') }} {{ $site['company_name'] }}. All rights reserved.</div>
            <div class="flex flex-wrap items-center justify-center sm:justify-end gap-4 sm:gap-6">
@foreach($site['legal_links'] as $legal)
@unless($loop->first)<span>•</span>@endunless
<a class="hover:text-slate-300 transition-colors" href="{{ $legal['url'] }}" target="_blank" rel="noopener noreferrer">{{ $legal['label'] }}</a>
@endforeach
</div>
        </div>
    </div></footer>
