<!DOCTYPE html>
<html lang="en">

<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>{{ config('app.name') }} - Notification Resubmitted</title>
    <style>
        body {
            font-family: -apple-system, BlinkMacSystemFont, 'Segoe UI', Roboto, Helvetica, Arial, sans-serif;
            background-color: #f8f9fa;
            margin: 0;
            padding: 20px;
        }

        .container {
            max-width: 560px;
            margin: 40px auto;
            background: #ffffff;
            border-radius: 8px;
            box-shadow: 0 2px 4px rgba(0, 0, 0, 0.1);
            padding: 30px;
            text-align: center;
        }

        h1 {
            color: #166534;
            font-size: 22px;
            margin-top: 0;
        }

        p {
            color: #444;
            line-height: 1.6;
        }
    </style>
</head>

<body>
    <div class="container">
        <h1>Notification resubmitted</h1>
        <p>
            The notification for <strong>{{ $failure->recipient }}</strong>
            ({{ data_get($failure->payload, 'title', '-') }}) has been queued again.
        </p>
        <p>Only channels that were not delivered will be sent.</p>
    </div>
</body>

</html>
