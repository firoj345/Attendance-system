<DOCTYPE html>
    <html lang=”en-US”>

    <head>
        <meta charset=”utf-8">
    </head>

    <body>
        <h2>Welcome to Klizos Solutions,  {{ $user->first_name }} {{ $user->last_name }}</h2>
        <p>Log in with your email in <a href="{{ env('APP_URL') }}" >Attendance System</a></p>
    </body>

    </html>
