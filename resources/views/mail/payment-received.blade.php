A school just paid via Chapa.

School:    {!! $school->name !!}
Plan:      {!! $planName !!}
Amount:    {!! number_format($subscription->amount, 2) !!} {!! $subscription->currency !!}
Paid at:   {!! $subscription->paid_at?->timezone('Africa/Addis_Ababa')->format('Y-m-d H:i') !!} (Addis)
@if ($subscription->period_end)
Paid until: {!! $subscription->period_end->timezone('Africa/Addis_Ababa')->format('Y-m-d') !!}
@endif
Chapa ref: {!! $subscription->provider_ref ?? '—' !!}
Tx ref:    {!! $subscription->id !!}

School: {!! route('admin.schools.show', $school->id) !!}
