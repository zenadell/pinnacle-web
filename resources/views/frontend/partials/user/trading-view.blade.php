<!-- ✅ Live Market Chart Section -->
<div class="row mt-4">
    <div class="col-12">
        <div class="card p-3 shadow-sm border-0" style="background-color: #0f172a; color: #fff;">
            <h4 class="mb-3">
                <i class="fas fa-chart-line text-warning me-2"></i> 
                {{ __('Live Market Chart') }}
            </h4>
            <div class="tradingview-widget-container">
                <div id="tradingview_chart" style="height: 500px;"></div>
            </div>
        </div>
    </div>
</div>

@push('script')
<!-- ✅ TradingView Script -->
<script src="https://s3.tradingview.com/tv.js"></script>
<script>
document.addEventListener("DOMContentLoaded", function () {
    new TradingView.widget({
        "width": "100%",
        "height": 500,
        "symbol": "BINANCE:BTCUSDT", // ✅ You can change to ETHUSD, EURUSD, AAPL, etc.
        "interval": "30",
        "timezone": "Etc/UTC",
        "theme": "dark",
        "style": "1",
        "locale": "en",
        "toolbar_bg": "#0f172a",
        "enable_publishing": false,
        "hide_legend": false,
        "save_image": false,
        "container_id": "tradingview_chart"
    });
});
</script>
@endpush
