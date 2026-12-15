{{ $from }} texted {{ $to }} on {{ $at }}:

{{ $body }}

@if ($optOut)
PIU-mail read this as a request to stop texts and marked the phone "No" for texts (and in Joby).
@endif
@if ($home)
Mailed home with this phone: {{ $home }}
@else
This phone did not match a mailed home.
@endif

Replies to this email don't reach the texter. Answer from your own phone or Joby.
