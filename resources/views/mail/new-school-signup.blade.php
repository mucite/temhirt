{!! $resubmit ? 'A school resubmitted its KYC details and is back in the review queue.' : 'A new school signed up and is waiting for KYC review.' !!}

School:    {!! $school->name !!}
License:   {!! $school->license_number !!}
Location:  {!! $school->city !!}, {!! $school->region !!}
School ph: {!! $school->phone !!}

Principal: {!! $principal->name !!}
Phone:     {!! $principal->phone !!}
Email:     {!! $principal->email !!}

Review: {!! route('admin.schools.show', $school->id) !!}
