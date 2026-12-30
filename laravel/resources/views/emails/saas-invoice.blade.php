{{-- The invoice of a subscription: its facts, and a button to the web page where it is printed or downloaded. --}}
@php($brand = \App\Support\MailPage::brand())
<x-mail-page :brand="$brand" :title="$paper['title'].' '.$paper['number']" :preheader="$intro">
    <p style="margin:0 0 20px;">{!! nl2br(e($intro)) !!}</p>
    <x-mail-button :href="$link" :accent="$brand['accent']">View invoice</x-mail-button>
    <x-mail-rows :rows="[['Billed to', $paper['buyer']['name']], ['Plan', $paper['item']['name']], ['Billing cycle', $paper['item']['cycle']], ['Invoice date', $paper['issued']], ['GST', $paper['tax']], ['Net paid', $paper['net']]]" />
    <p style="margin:0;font-size:13px;color:#667085;">The button opens your invoice in the browser. There you can print it or download it as a PDF; you do not need to sign in. Please share this link only with people who may see the invoice.</p>
</x-mail-page>
