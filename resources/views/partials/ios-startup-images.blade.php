{{-- What an installed web app shows on iOS before it has painted anything; see App\Support\IosStartupImages. --}}
@foreach (\App\Support\IosStartupImages::links() as $image)
    <link rel="apple-touch-startup-image" media="{{ $image['media'] }}" href="{{ $image['href'] }}">
@endforeach
