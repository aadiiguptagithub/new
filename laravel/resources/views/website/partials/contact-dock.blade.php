{{-- Floating quick-contact buttons. --}}
<nav class="contact-dock" aria-label="Quick contact" data-ws-dock hidden>
    <button type="button" title="Book a demo" aria-label="Book a {{ $brand }} demo" class="inline-flex items-center justify-center gap-2 whitespace-nowrap focus-visible:outline-none focus-visible:ring-1 focus-visible:ring-ring disabled:pointer-events-none disabled:opacity-50 [&amp;_svg]:pointer-events-none [&amp;_svg]:size-4 [&amp;_svg]:shrink-0 contact-dock-action contact-dock-book" data-ws-contact>
        <svg xmlns="http://www.w3.org/2000/svg" width="24" height="24" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M8 2v3"/><path d="M16 2v3"/><rect x="3" y="3" width="18" height="18" rx="2"/><path d="M3 9h18"/></svg>
        <span>Book</span>
    </button>@if($site['whatsapp_url'])

    <a href="{{ $site['whatsapp_url'] }}" target="_blank" rel="noopener noreferrer" class="contact-dock-action contact-dock-whatsapp" title="Chat on WhatsApp" aria-label="Chat with {{ $brand }} on WhatsApp">
        <svg viewBox="0 0 24 24" fill="currentColor" stroke="none" aria-hidden="true"><path fill-rule="evenodd" clip-rule="evenodd" d="M12.04 2a9.91 9.91 0 0 0-8.57 14.88L2.05 22l5.26-1.38A9.91 9.91 0 1 0 12.04 2Zm0 1.82a8.09 8.09 0 1 1-4.12 15.05l-.29-.17-3.12.82.83-3.04-.19-.31a8.09 8.09 0 0 1 6.89-12.35Z"/><path d="M9.53 7.82c-.19-.41-.39-.42-.57-.43h-.49c-.17 0-.44.06-.67.31-.23.25-.88.86-.88 2.09s.9 2.42 1.03 2.59c.13.17 1.74 2.78 4.29 3.79 2.12.83 2.55.67 3.01.62.46-.04 1.48-.6 1.69-1.19.21-.59.21-1.09.15-1.19-.06-.1-.23-.17-.49-.3-.25-.13-1.49-.74-1.72-.82-.23-.08-.4-.13-.57.13-.17.25-.65.82-.8.99-.15.17-.3.19-.55.06-.25-.13-1.07-.39-2.04-1.26-.75-.67-1.26-1.5-1.41-1.76-.15-.25-.02-.39.11-.52.11-.11.25-.3.38-.44.13-.15.17-.25.25-.42.08-.17.04-.32-.02-.44-.06-.13-.56-1.37-.78-1.86Z"/></svg>
        <span>WhatsApp</span>
    </a>
@endif
@if($site['tel_url'])

    <a href="{{ $site['tel_url'] }}" class="contact-dock-action contact-dock-call" title="Call {{ $site['phone'] }}" aria-label="Call {{ $brand }} on {{ $site['phone'] }}">
        <svg xmlns="http://www.w3.org/2000/svg" width="24" height="24" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M13 2a9 9 0 0 1 9 9"/><path d="M13 6a5 5 0 0 1 5 5"/><path d="M13.832 16.568a1 1 0 0 0 1.213-.303l.355-.465A2 2 0 0 1 17 15h3a2 2 0 0 1 2 2v3a2 2 0 0 1-2 2A18 18 0 0 1 2 4a2 2 0 0 1 2-2h3a2 2 0 0 1 2 2v3a2 2 0 0 1-.8 1.6l-.468.351a1 1 0 0 0-.292 1.233 14 14 0 0 0 6.392 6.384"/></svg>
        <span>Call</span>
    </a>
@endif</nav>
