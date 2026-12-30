{{-- "Label: value" lines of an email. --}}
@props(['rows'])
<table role="presentation" width="100%" cellspacing="0" cellpadding="0" style="margin:0 0 20px;font-size:14px;line-height:1.5;border-top:1px solid #e8ebf0;">
    @foreach($rows as [$label, $value])
        <tr>
            <td style="padding:10px 14px 10px 0;border-bottom:1px solid #e8ebf0;color:#667085;width:38%;vertical-align:top;">{{ $label }}</td>
            <td align="right" style="padding:10px 0;border-bottom:1px solid #e8ebf0;font-weight:600;color:#0f172a;vertical-align:top;">{{ $value }}</td>
        </tr>
    @endforeach
</table>
