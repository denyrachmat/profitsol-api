<!DOCTYPE html>
<html lang="en">

<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>{{ config('app.name') }} - Notification Delivery Failed</title>
    <style>
        body {
            font-family: -apple-system, BlinkMacSystemFont, 'Segoe UI', Roboto, Helvetica, Arial, sans-serif;
            background-color: #f8f9fa;
            margin: 0;
            padding: 20px;
        }

        .container {
            max-width: 600px;
            margin: 0 auto;
            background: #ffffff;
            border-radius: 8px;
            box-shadow: 0 2px 4px rgba(0, 0, 0, 0.1);
            padding: 30px;
        }

        h1 {
            color: #b91c1c;
            font-size: 22px;
            margin-top: 0;
        }

        p {
            color: #444;
            line-height: 1.6;
            margin: 12px 0;
        }

        table {
            width: 100%;
            border-collapse: collapse;
            margin: 16px 0;
        }

        th, td {
            text-align: left;
            padding: 8px;
            border-bottom: 1px solid #e8e8e8;
            vertical-align: top;
            font-size: 14px;
        }

        th {
            width: 140px;
            color: #666;
        }

        .error {
            background: #fef2f2;
            border: 1px solid #fecaca;
            border-radius: 6px;
            padding: 12px;
            color: #991b1b;
            font-family: ui-monospace, SFMono-Regular, Menlo, Consolas, monospace;
            font-size: 12px;
            word-break: break-word;
        }

        .button {
            display: inline-block;
            padding: 12px 24px;
            background-color: #3490dc;
            color: #ffffff !important;
            text-decoration: none;
            border-radius: 4px;
            margin: 20px 0;
        }

        .footer {
            margin-top: 30px;
            padding-top: 16px;
            border-top: 1px solid #e8e8e8;
            color: #999;
            font-size: 12px;
        }
    </style>
</head>

<body>
    <div class="container">
        <h1>Notification delivery failed</h1>

        <p>A notification could not be delivered and has been recorded for review.</p>

        <table>
            <tr>
                <th>Recipient</th>
                <td>{{ $failure->recipient }}</td>
            </tr>
            <tr>
                <th>Title</th>
                <td>{{ data_get($failure->payload, 'title', '-') }}</td>
            </tr>
            <tr>
                <th>Type</th>
                <td>{{ data_get($failure->payload, 'type', '-') }}</td>
            </tr>
            <tr>
                <th>Failed at</th>
                <td>{{ optional($failure->failed_at)->toDateTimeString() ?? '-' }}</td>
            </tr>
        </table>

        <div class="error">{{ \Illuminate\Support\Str::limit($failure->error, 500) }}</div>

        <div style="text-align: center;">
            <a href="{{ $resubmitUrl }}" class="button">Resubmit Notification</a>
        </div>

        <div class="footer">
            Only channels that were not delivered will be sent when you resubmit. This link expires in 7 days.
        </div>
    </div>
</body>

</html>
