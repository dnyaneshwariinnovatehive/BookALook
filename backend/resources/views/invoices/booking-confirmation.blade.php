<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <title>BookALook Booking Confirmation</title>
    <style>
        body { font: 14px DejaVu Sans, sans-serif; color: #262039; margin: 32px; }
        h1 { color: #6534a5; }
        dt { font-weight: bold; margin-top: 14px; }
        dd { margin: 4px 0 0; }
    </style>
</head>
<body>
    <h1>BookALook Booking Confirmation</h1>
    <dl>
        <dt>Salon</dt>
        <dd>{{ $appointment->salon?->name }}</dd>
        <dd>{{ $appointment->salon?->address }}</dd>
        <dt>Appointment date and time (India)</dt>
        <dd>{{ \Illuminate\Support\Carbon::parse($appointment->appointment_date)->format('d M Y') }} at {{ \Illuminate\Support\Carbon::parse($appointment->start_time)->format('g:i A') }}</dd>
    </dl>
    <p>Your final invoice will be available in BookALook after the appointment is completed.</p>
</body>
</html>
