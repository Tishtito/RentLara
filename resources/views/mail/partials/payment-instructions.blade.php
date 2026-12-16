{{--
    How to pay (App\Support\PaymentInstructions), shared by the bill email and the PDF: inline styles only, and no
    blank lines inside the HTML (markdown mail would end the block there). Nothing when the property has no details.
    $columns = methods side by side: 1 for email (phones), 2 in the PDF so a bill stays on one page.
--}}
@php($pay = \App\Support\PaymentInstructions::for($invoice->unit->property->payment_details, $invoice->unit->unit_number))
@php($columns = $columns ?? 1)
@if ($pay)
<table style="width:100%; margin:18px 0; border-collapse:collapse; font-size:13px; border:1px solid #ddd;">
<tr><td colspan="{{ $columns }}" style="padding:10px 12px 4px; font-weight:bold; font-size:15px;">How to pay</td></tr>
@foreach (array_chunk($pay['methods'], $columns) as $row)
<tr>
@foreach ($row as $method)
<td style="padding:4px 12px; width:{{ intdiv(100, $columns) }}%; vertical-align:top;">
<table style="width:100%; border-collapse:collapse; font-size:13px;">
<tr><td colspan="2" style="padding:4px 0 2px; font-weight:bold;">{{ $method['title'] }}</td></tr>
@foreach ($method['lines'] as $line)
<tr><td style="padding:2px 10px 2px 0; color:#777; width:{{ $columns > 1 ? 45 : 35 }}%; vertical-align:top;">{{ $line['label'] }}</td><td style="padding:2px 0;">{{ $line['value'] }}</td></tr>
@endforeach
</table>
</td>
@endforeach
@if (count($row) < $columns)
<td></td>
@endif
</tr>
@endforeach
@if ($pay['note'])
<tr><td colspan="{{ $columns }}" style="padding:8px 12px 2px;">{!! preg_replace('/\R+/u', '<br>', e($pay['note'])) !!}</td></tr>
@endif
<tr><td colspan="{{ $columns }}" style="padding:0 0 8px;"></td></tr>
</table>
@endif
