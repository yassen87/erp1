<!-- Shared Branch Location Picker Modal & Helpers (Android / iPhone / Map) -->
<div id="branch-map-picker-modal" class="modal" style="z-index: 9999;">
    <div class="modal-content" style="border-radius: 16px; padding: 18px; max-width: 680px; width: 95%;">
        <div style="display:flex; justify-content:space-between; align-items:center; border-bottom:1px solid var(--line); padding-bottom:10px; margin-bottom:12px;">
            <h3 style="margin:0; font-size:16px;">🗺️ تحديد موقع الفرع على الخريطة (نطاق الحضور 100 متر)</h3>
            <button type="button" class="btn small" onclick="closeBranchMapPicker()">✕</button>
        </div>

        <div style="display:flex; gap:8px; flex-wrap:wrap; margin-bottom:10px;">
            <input type="text" id="map-search-query" placeholder="ابحث عن مكان أو الصق رابط خرائط جوجل / أبل أو إحداثيات (lat, lng)..." style="flex:1; min-width:220px; padding:8px 10px; border:1px solid var(--line); border-radius:8px;">
            <button type="button" class="btn small primary" onclick="searchOrParseMapInput()">🔍 بحث / تطبيق</button>
            <button type="button" class="btn small" onclick="centerMapOnMyGPS(this)">📍 موقعي الحالي</button>
        </div>

        <div id="branch-leaflet-map" style="width:100%; height:340px; border-radius:12px; border:1px solid var(--line); background:#f1f5f9;"></div>

        <div style="display:flex; justify-content:space-between; align-items:center; flex-wrap:wrap; gap:10px; margin-top:12px;">
            <div style="font-size:12.5px; color:var(--muted);">
                الإحداثيات المختارة: <strong id="map-picked-coords" style="color:var(--ink); direction:ltr; display:inline-block;">-</strong>
                <span class="badge" style="margin-right:6px;">الدائرة = 100 متر</span>
            </div>
            <div style="display:flex; gap:8px;">
                <button type="button" class="btn" onclick="closeBranchMapPicker()">إلغاء</button>
                <button type="button" class="btn primary" onclick="confirmBranchMapPicker()">✅ اعتماد هذا الموقع</button>
            </div>
        </div>
    </div>
</div>

<script>
(function () {
    let mapInstance = null;
    let mapMarker = null;
    let mapCircle = null;
    let targetLatInput = null;
    let targetLngInput = null;
    let pickedLat = 30.0444200;
    let pickedLng = 31.2357120;
    let leafletLoaded = false;

    window.extractCoordsFromText = function (raw) {
        if (!raw) return null;
        const text = String(raw).trim();
        // 1. Google Maps @lat,lng or !3dlat!4dlng
        let m = text.match(/@(-?\d+(?:\.\d+)?),(-?\d+(?:\.\d+)?)/);
        if (!m) m = text.match(/!3d(-?\d+(?:\.\d+)?)!4d(-?\d+(?:\.\d+)?)/);
        // 2. ?q=lat,lng or ?ll=lat,lng or center=lat,lng
        if (!m) m = text.match(/[?&](?:q|ll|center)=(-?\d+(?:\.\d+)?),(-?\d+(?:\.\d+)?)/);
        // 3. Plain "lat, lng"
        if (!m) m = text.match(/^\s*(-?\d{1,3}(?:\.\d+)?)\s*[,\s]\s*(-?\d{1,3}(?:\.\d+)?)\s*$/);
        if (!m) return null;
        const lat = parseFloat(m[1]);
        const lng = parseFloat(m[2]);
        if (isNaN(lat) || isNaN(lng) || lat < -90 || lat > 90 || lng < -180 || lng > 180) return null;
        return { lat, lng };
    };

    window.applyMapLinkPrompt = function (latInput, lngInput) {
        const val = prompt('الصق رابط الموقع من خرائط جوجل أو خرائط أبل، أو اكتب الإحداثيات (مثال: 30.0444, 31.2357):');
        if (!val) return;
        const coords = window.extractCoordsFromText(val);
        if (!coords) {
            alert('تعذر استخراج الإحداثيات من النص. تأكد من لصق رابط خرائط يحتوي على الإحداثيات أو كتابة خط العرض والطول مثل: 30.0444, 31.2357');
            return;
        }
        latInput.value = coords.lat.toFixed(7);
        lngInput.value = coords.lng.toFixed(7);
    };

    window.fillLocationFromGPS = function (latInput, lngInput, btn) {
        if (!navigator.geolocation) {
            alert('المتصفح لا يدعم تحديد الموقع. يمكنك اختيار الموقع من الخريطة أو لصق رابط خرائط جوجل.');
            return;
        }
        const origText = btn ? btn.textContent : '';
        if (btn) {
            btn.disabled = true;
            btn.textContent = '⏳ جاري التحديد...';
        }
        const done = () => {
            if (btn) {
                btn.disabled = false;
                btn.textContent = origText;
            }
        };
        const onSuccess = (pos) => {
            latInput.value = pos.coords.latitude.toFixed(7);
            lngInput.value = pos.coords.longitude.toFixed(7);
            done();
        };
        const onFinalError = (err) => {
            done();
            const isInsecure = window.location.protocol !== 'https:' && window.location.hostname !== 'localhost' && window.location.hostname !== '127.0.0.1';
            let msg = 'تعذر تحديد الموقع تلقائياً (' + err.message + ').';
            if (isInsecure) {
                msg += '\n\nملاحظة للآيفون والأندرويد: المتصفح يمنع الـ GPS عبر HTTP غير الآمن؛ يمكنك استخدام زر "🗺️ خريطة" أو لصق رابط خرائط جوجل بدلاً من ذلك.';
            } else {
                msg += '\nتأكد من تفعيل خدمة الموقع (Location) في إعدادات الهاتف والسماح للمتصفح، أو استخدم زر "🗺️ خريطة".';
            }
            alert(msg);
        };

        navigator.geolocation.getCurrentPosition(
            onSuccess,
            () => {
                navigator.geolocation.getCurrentPosition(
                    onSuccess,
                    onFinalError,
                    { enableHighAccuracy: false, timeout: 15000, maximumAge: 60000 }
                );
            },
            { enableHighAccuracy: true, timeout: 15000, maximumAge: 0 }
        );
    };

    function loadLeafletAssets(cb) {
        if (leafletLoaded && window.L) {
            cb();
            return;
        }
        if (!document.getElementById('leaflet-css')) {
            const link = document.createElement('link');
            link.id = 'leaflet-css';
            link.rel = 'stylesheet';
            link.href = 'https://unpkg.com/leaflet@1.9.4/dist/leaflet.css';
            document.head.appendChild(link);
        }
        if (window.L) {
            leafletLoaded = true;
            cb();
            return;
        }
        const script = document.createElement('script');
        script.src = 'https://unpkg.com/leaflet@1.9.4/dist/leaflet.js';
        script.onload = () => {
            leafletLoaded = true;
            cb();
        };
        script.onerror = () => {
            alert('تعذر تحميل الخريطة (تأكد من الاتصال بالإنترنت). يمكنك لصق رابط خرائط جوجل بدلاً من ذلك.');
        };
        document.body.appendChild(script);
    }

    function updatePickedUI(lat, lng, recenter) {
        pickedLat = lat;
        pickedLng = lng;
        document.getElementById('map-picked-coords').textContent = lat.toFixed(7) + ', ' + lng.toFixed(7);
        if (mapMarker) mapMarker.setLatLng([lat, lng]);
        if (mapCircle) mapCircle.setLatLng([lat, lng]);
        if (recenter && mapInstance) mapInstance.setView([lat, lng], Math.max(mapInstance.getZoom(), 16));
    }

    window.openBranchMapPicker = function (latInput, lngInput) {
        targetLatInput = latInput;
        targetLngInput = lngInput;
        const curLat = parseFloat(latInput.value);
        const curLng = parseFloat(lngInput.value);
        if (!isNaN(curLat) && !isNaN(curLng)) {
            pickedLat = curLat;
            pickedLng = curLng;
        }
        document.getElementById('branch-map-picker-modal').classList.add('open');

        loadLeafletAssets(() => {
            setTimeout(() => {
                if (!mapInstance) {
                    mapInstance = L.map('branch-leaflet-map').setView([pickedLat, pickedLng], 16);
                    L.tileLayer('https://{s}.tile.openstreetmap.org/{z}/{x}/{y}.png', {
                        maxZoom: 19,
                        attribution: '© OpenStreetMap'
                    }).addTo(mapInstance);

                    mapMarker = L.marker([pickedLat, pickedLng], { draggable: true }).addTo(mapInstance);
                    mapCircle = L.circle([pickedLat, pickedLng], {
                        radius: 100,
                        color: '#2563eb',
                        fillColor: '#3b82f6',
                        fillOpacity: 0.18
                    }).addTo(mapInstance);

                    mapMarker.on('dragend', () => {
                        const p = mapMarker.getLatLng();
                        updatePickedUI(p.lat, p.lng, false);
                    });
                    mapInstance.on('click', (e) => {
                        updatePickedUI(e.latlng.lat, e.latlng.lng, false);
                    });
                } else {
                    mapInstance.invalidateSize();
                }
                updatePickedUI(pickedLat, pickedLng, true);
            }, 80);
        });
    };

    window.closeBranchMapPicker = function () {
        document.getElementById('branch-map-picker-modal').classList.remove('open');
    };

    window.confirmBranchMapPicker = function () {
        if (targetLatInput && targetLngInput) {
            targetLatInput.value = pickedLat.toFixed(7);
            targetLngInput.value = pickedLng.toFixed(7);
        }
        window.closeBranchMapPicker();
    };

    window.centerMapOnMyGPS = function (btn) {
        if (!navigator.geolocation) return;
        const orig = btn.textContent;
        btn.disabled = true;
        btn.textContent = '⏳';
        navigator.geolocation.getCurrentPosition(
            (pos) => {
                btn.disabled = false;
                btn.textContent = orig;
                updatePickedUI(pos.coords.latitude, pos.coords.longitude, true);
            },
            (err) => {
                btn.disabled = false;
                btn.textContent = orig;
                alert('تعذر تحديد موقعك: ' + err.message);
            },
            { enableHighAccuracy: true, timeout: 15000, maximumAge: 0 }
        );
    };

    window.searchOrParseMapInput = async function () {
        const q = (document.getElementById('map-search-query').value || '').trim();
        if (!q) return;
        const coords = window.extractCoordsFromText(q);
        if (coords) {
            updatePickedUI(coords.lat, coords.lng, true);
            return;
        }
        try {
            const resp = await fetch('https://nominatim.openstreetmap.org/search?format=json&limit=1&q=' + encodeURIComponent(q));
            const data = await resp.json();
            if (Array.isArray(data) && data.length > 0) {
                updatePickedUI(parseFloat(data[0].lat), parseFloat(data[0].lon), true);
            } else {
                alert('لم يتم العثور على نتائج لهذا البحث.');
            }
        } catch (e) {
            alert('تعذر البحث عن الموقع حالياً.');
        }
    };
})();
</script>
