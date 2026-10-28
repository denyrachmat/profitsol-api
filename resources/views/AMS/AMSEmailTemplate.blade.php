@component('mail::message')
  # {{$data->subject}}
  {!!$data->content!!}

  @component('mail::button', ['url' => $link ?? $approve])
  Open Approval
  @endcomponent
@endcomponent
