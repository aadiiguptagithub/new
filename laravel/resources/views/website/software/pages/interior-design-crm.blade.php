{{-- Interior Design CRM: how the work moves, with pictures of the app. Prices, features and questions around it come from SaaS Admin. --}}
@php
    $picture = fn (string $name): string => asset('site/images/software/'.$name.'.webp');
    $steps = [
        ['icon' => 'phone', 'title' => 'Enquiry', 'text' => 'The lead comes in and gets an owner and a call date.'],
        ['icon' => 'location', 'title' => 'Site visit', 'text' => 'Measurements, photos and the client\'s answer from the site.'],
        ['icon' => 'calculator', 'title' => 'BOQ', 'text' => 'Rooms, items and rates, checked by your BOQ lead.'],
        ['icon' => 'file', 'title' => 'Quotation', 'text' => 'Your logo and design, sent as a link or a PDF.'],
        ['icon' => 'home', 'title' => 'Project', 'text' => 'The final quotation opens the client and the project.'],
    ];
    $rows = [
        [
            'title' => 'The whole story of an enquiry on one screen',
            'text' => 'Open a lead and see who handles it, what was said on the last call and which stage it has reached. Call, WhatsApp, follow-up and site visit are one tap away.',
            'points' => ['Owner, stage and next follow-up together', 'Every call and remark saved with its time', 'Requirements, BOQ and files under the same lead'],
            'image' => 'interior-lead', 'width' => 1400, 'height' => 714, 'alt' => 'A lead with its owner, last call, deal value and journey from call to final',
        ],
        [
            'title' => 'The site visit comes back as a report, not a phone call',
            'text' => 'Your site visitor works from the phone. The time of starting, reaching and finishing is recorded with GPS, and the office reviews the report before the BOQ begins.',
            'points' => ['Reached and finished time with GPS', 'Photos, videos, measurements and floor plan', 'The client\'s answer: BOQ now, later or no'],
            'image' => 'interior-visit', 'width' => 640, 'height' => 1234, 'phone' => true, 'alt' => 'Site visit report on a phone with start, reached and submitted times',
        ],
        [
            'title' => 'A BOQ built room by room, with rates you trust',
            'text' => 'Pick items from your own rate list or begin with a ready template. Material, labour and markup are separate, and the total follows every change.',
            'points' => ['Rooms, categories and items in one sheet', 'Material, labour and markup for each item', 'Every version saved: V1, V2, V3'],
            'image' => 'interior-boq-items', 'width' => 1400, 'height' => 968, 'alt' => 'Room-wise BOQ with quantity, material, labour, markup and line amounts',
        ],
        [
            'title' => 'A quotation that looks like your studio made it',
            'text' => 'Choose one of 11 designs. The client opens it on a link or as a PDF and can write the change they want on the same page. You see when the link was opened.',
            'points' => ['Your logo, address and GSTIN on top', 'Web link and PDF from the same quotation', 'The client\'s change note reaches your team'],
            'image' => 'interior-quotation', 'width' => 1100, 'height' => 1240, 'page' => true, 'alt' => 'Branded interior quotation with rooms, items, rates and amounts',
        ],
    ];
    $screens = [
        ['image' => 'interior-dashboard', 'title' => 'Dashboard', 'text' => 'Leads, projects and approved value for the owner.'],
        ['image' => 'interior-leads', 'title' => 'Lead directory', 'text' => 'Search, filter and update every enquiry.'],
        ['image' => 'interior-templates', 'title' => 'BOQ templates', 'text' => 'Full homes, kitchens and offices, ready to apply.'],
        ['image' => 'interior-rates', 'title' => 'Rate catalogue', 'text' => 'Your items with material and labour rates.'],
    ];
    $people = [
        ['icon' => 'chart', 'title' => 'Owner and manager', 'text' => 'See every lead, visit and quotation, and what each person has to do today.'],
        ['icon' => 'phone', 'title' => 'Sales', 'text' => 'Get your own leads with reminders, plan the visit and pass the client on for costing.'],
        ['icon' => 'location', 'title' => 'Site visitor', 'text' => 'Open the visit on the phone, reach the site, add photos and measurements, submit.'],
        ['icon' => 'calculator', 'title' => 'BOQ team', 'text' => 'Read the site report, build the BOQ and prepare the quotation. The BOQ lead approves it.'],
    ];
@endphp
<section class="sw-section" id="how-it-works" aria-labelledby="software-steps">
    <div class="sw-inner">
        <div class="sw-head">
            <span class="pricing-badge"><x-icon name="list" /><span>How it works</span></span>
            <h2 id="software-steps">One lead. <span>Five clear steps.</span></h2>
            <p>The next person always knows what to do, because the lead carries everything with it.</p>
        </div>
        <ol class="sw-steps">
            @foreach($steps as $step)
                <li>
                    <span class="sw-icon"><x-icon :name="$step['icon']" /></span>
                    <h3>{{ $step['title'] }}</h3>
                    <p>{{ $step['text'] }}</p>
                </li>
            @endforeach
        </ol>
    </div>
</section>

<section class="sw-section" aria-label="Inside the software">
    <div class="sw-inner sw-rows">
        @foreach($rows as $row)
            <article class="sw-row">
                <div class="sw-row-copy">
                    <h2>{{ $row['title'] }}</h2>
                    <p>{{ $row['text'] }}</p>
                    <ul class="sw-ticks">
                        @foreach($row['points'] as $point)<li><x-icon name="check" />{{ $point }}</li>@endforeach
                    </ul>
                </div>
                <div class="sw-row-image {{ isset($row['phone']) ? 'is-phone' : '' }} {{ isset($row['page']) ? 'is-page' : '' }}">
                    <img src="{{ $picture($row['image']) }}" alt="{{ $row['alt'] }}" width="{{ $row['width'] }}" height="{{ $row['height'] }}" loading="lazy" decoding="async">
                </div>
            </article>
        @endforeach
    </div>
</section>

<section class="sw-section" aria-labelledby="software-screens">
    <div class="sw-inner">
        <div class="sw-head">
            <span class="pricing-badge"><x-icon name="eye" /><span>App screens</span></span>
            <h2 id="software-screens">See it <span>before you sign up.</span></h2>
        </div>
        <div class="sw-screens">
            @foreach($screens as $screen)
                <figure>
                    <img src="{{ $picture($screen['image']) }}" alt="{{ $screen['title'] }} screen" width="1300" height="813" loading="lazy" decoding="async">
                    <figcaption><strong>{{ $screen['title'] }}</strong><span>{{ $screen['text'] }}</span></figcaption>
                </figure>
            @endforeach
        </div>
    </div>
</section>

<section class="sw-section" aria-labelledby="software-people">
    <div class="sw-inner">
        <div class="sw-head">
            <span class="pricing-badge"><x-icon name="group" /><span>For the whole studio</span></span>
            <h2 id="software-people">Everyone opens <span>their own work.</span></h2>
        </div>
        <div class="sw-people">
            @foreach($people as $person)
                <div>
                    <span class="sw-icon"><x-icon :name="$person['icon']" /></span>
                    <h3>{{ $person['title'] }}</h3>
                    <p>{{ $person['text'] }}</p>
                </div>
            @endforeach
        </div>
    </div>
</section>
