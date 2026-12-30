{{-- What the client's private link loads: the quotation as sent, and the notes the client already wrote on it. --}}
@use('App\Support\DisplayTime')
@include('workspace.quotations.document')
<ol data-quotation-remark-source>
    @foreach($remarks as $remark)
        <li data-remark-at="{{ DisplayTime::format($remark->created_at, 'd M Y, g:i a', true) }}" data-remark-name="{{ $remark->author_name }}">{{ $remark->body }}</li>
    @endforeach
</ol>
