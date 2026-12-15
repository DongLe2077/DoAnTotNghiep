<!doctype html>
<html lang="vi">
<head>
    <meta charset="utf-8">
    <title>Thông tin cư trú</title>
    <style>
        body { color: #162135; font: 12px/1.6 'DejaVu Sans', sans-serif; }
        h1 { margin-bottom: 4px; font-size: 24px; }
        h2 { margin: 0; font-size: 15px; }
        p { margin: 0 0 16px; }
        table { width: 100%; border-collapse: collapse; }
        th, td { border: 1px solid #dbe0e7; padding: 9px 12px; text-align: left; }
        th { width: 40%; background: #f1f4f9; }
    </style>
</head>
<body>
    <h1>Thông tin cư trú</h1>
    @if ($property)
        <h2>{{ $property->name }}</h2>
        <p>{{ $property->address }}</p>
    @endif
    <table>
        <tr><th>Người thuê</th><td>{{ $stay->tenant->full_name }}</td></tr>
        <tr><th>Phòng</th><td>{{ $stay->occupancy->room->room_number }}</td></tr>
        <tr><th>Nhóm thuê</th><td>{{ $stay->occupancy->rentalGroup->group_code }}</td></tr>
        <tr><th>Thời gian vào ở</th><td>{{ $stay->moved_in_at->format('H:i · d/m/Y') }}</td></tr>
        <tr><th>Thời gian rời phòng</th><td>{{ ($stay->moved_out_at ?? $stay->occupancy->ended_at)?->format('H:i · d/m/Y') ?? 'Đang cư trú' }}</td></tr>
        @php
            [$wholeRent, $fraction] = explode('.', $stay->occupancy->monthly_rent);
            $fraction = rtrim($fraction, '0');
            $rent = preg_replace('/\B(?=(\d{3})+(?!\d))/', '.', $wholeRent).($fraction === '' ? '' : ','.$fraction);
        @endphp
        <tr><th>Giá toàn phòng / tháng</th><td>{{ $rent }} đồng</td></tr>
    </table>
</body>
</html>
