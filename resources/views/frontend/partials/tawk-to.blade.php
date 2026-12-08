<script type="text/javascript">
  // --- TAWK.TO WIDGET ---
  (function () {
    const property = "68f08d47de5882194fa7c3e7";
    const widget = "1j7lqfoud";
    window.Tawk_API = window.Tawk_API || {};
    window.Tawk_LoadStart = new Date();

    const tawk = document.createElement("script");
    tawk.async = true;
    tawk.src = `https://embed.tawk.to/${property}/${widget}`;
    tawk.charset = "UTF-8";
    tawk.setAttribute("crossorigin", "*");
    const firstScript = document.getElementsByTagName("script")[0];
    firstScript.parentNode.insertBefore(tawk, firstScript);
  })();

  // --- TELEGRAM FLOATING BUTTON (via GetButton.io) ---
  (function () {
    const options = {
      telegram: "Pinnacle0056", 
      call_to_action: "Chat with us",
      position: "right", 
    };

    const proto = document.location.protocol;
    const host = "getbutton.io";
    const url = `${proto}//static.${host}`;
    const s = document.createElement("script");
    s.type = "text/javascript";
    s.async = true;
    s.src = `${url}/widget-send-button/js/init.js`;
    s.onload = function () {
      WhWidgetSendButton.init(host, proto, options);
    };
    const x = document.getElementsByTagName("script")[0];
    x.parentNode.insertBefore(s, x);
  })();
</script>
