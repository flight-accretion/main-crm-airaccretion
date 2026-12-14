(function () {
    'use strict';

    function initProductChart() {
        const root = document.getElementById('sd-product-chart');

        if (!root || root.dataset.initialized === 'true') {
            return;
        }

        root.dataset.initialized = 'true';

        const donut = document.getElementById('sd-product-donut');
        const legend = document.getElementById('sd-product-chart-legend');
        const totalElement = document.getElementById('sd-product-chart-total');
        const labelElement = document.getElementById('sd-product-chart-label');
        const emptyElement = document.getElementById('sd-product-chart-empty');

        const labels = {
            'Total': 'Total leads',
            'Active': 'Active leads',
            'Confirmed/Complete': 'Completed leads',
            'Cancelled': 'Cancelled leads'
        };

        const palette = [
            '#244b8e',
            '#169e91',
            '#e0a12b',
            '#7864b5',
            '#3d8ed0',
            '#e07868',
            '#699c54',
            '#a25e92',
            '#668ca2',
            '#bd9363',
            '#596caa',
            '#82b5aa',
            '#c3a74e'
        ];

        const colorMap = new Map();

        let products = {};
        let mode = 'Total';
        let chart = null;
        let revision = 0;
        let renderQueue = Promise.resolve();

        try {
            products = JSON.parse(root.dataset.products || '{}');
        } catch (error) {
            console.error('Invalid product summary data', error);
        }

        function count(value) {
            const number = Number(value);

            return Number.isFinite(number)
                ? Math.max(0, Math.trunc(number))
                : 0;
        }

        function colorFor(name) {
            if (!colorMap.has(name)) {
                const index = colorMap.size;

                colorMap.set(
                    name,
                    index < palette.length
                        ? palette[index]
                        : `hsl(${(index * 137.508) % 360}, 55%, 48%)`
                );
            }

            return colorMap.get(name);
        }

        function getRows() {
            return Object.entries(products)
                .filter(([name]) => {
                    const normalized = name.trim().toLowerCase();

                    return normalized !== 'no requirement'
                        && normalized !== 'empty';
                })
                .map(([name, counts]) => ({
                    name: name,
                    value: count(counts?.[mode]),
                    color: colorFor(name)
                }))
                .filter(row => row.value > 0)
                .sort((a, b) => b.value - a.value);
        }

        function renderLegend(rows, total) {
            legend.replaceChildren();

            rows.forEach(row => {
                const item = document.createElement('div');

                item.className = 'sd-product-legend-row';
                item.style.cursor = 'default';

                const dot = document.createElement('span');

                dot.className = 'sd-product-legend-dot';
                dot.style.backgroundColor = row.color;

                const details = document.createElement('span');

                const name = document.createElement('span');

                name.className = 'sd-product-legend-name';
                name.textContent = row.name;

                const percentage = document.createElement('span');

                percentage.className = 'sd-product-legend-percent';

                percentage.textContent = (
                    total > 0
                        ? row.value / total * 100
                        : 0
                ).toFixed(1) + '%';

                const value = document.createElement('strong');

                value.className = 'sd-product-legend-count';
                value.textContent = row.value.toLocaleString('en-IN');

                details.append(name, percentage);
                item.append(dot, details, value);
                legend.appendChild(item);
            });
        }

        async function render() {
            if (!root.getClientRects().length) {
                return;
            }

            const rows = getRows();

            const total = rows.reduce(
                (sum, row) => sum + row.value,
                0
            );

            totalElement.textContent = total.toLocaleString('en-IN');
            labelElement.textContent = labels[mode];

            renderLegend(rows, total);

            if (chart) {
                chart.destroy();
                chart = null;
            }

            donut.replaceChildren();

            emptyElement.hidden = total > 0;

            if (!total) {
                return;
            }

            if (typeof window.ApexCharts !== 'function') {
                console.error('ApexCharts is not loaded.');
                return;
            }

            chart = new window.ApexCharts(donut, {
                chart: {
                    type: 'donut',
                    width: '100%',
                    height: '100%',
                    toolbar: {
                        show: false
                    },
                    animations: {
                        enabled: false
                    },
                    redrawOnParentResize: true,
                    redrawOnWindowResize: true
                },

                series: rows.map(row => row.value),

                labels: rows.map(row => row.name),

                colors: rows.map(row => row.color),

                legend: {
                    show: false
                },

                dataLabels: {
                    enabled: false
                },

                stroke: {
                    width: 0
                },

                plotOptions: {
                    pie: {
                        expandOnClick: false,
                        donut: {
                            size: '68%',
                            labels: {
                                show: false
                            }
                        }
                    }
                },

                tooltip: {
                    y: {
                        formatter: function (value) {
                            const percent = total
                                ? (value / total * 100).toFixed(1)
                                : '0.0';

                            return value + ' leads (' + percent + '%)';
                        }
                    }
                },

                states: {
                    active: {
                        filter: {
                            type: 'none'
                        }
                    }
                }
            });

            await chart.render();
        }

        function scheduleRender() {
            const requested = ++revision;

            requestAnimationFrame(function () {
                renderQueue = renderQueue
                    .catch(function (error) {
                        console.error('Product chart error', error);
                    })
                    .then(function () {
                        if (requested === revision) {
                            return render();
                        }
                    });
            });
        }

        root.querySelectorAll('[data-product-chart-mode]')
            .forEach(button => {
                button.addEventListener('click', function () {
                    mode = button.dataset.productChartMode;

                    root.querySelectorAll('[data-product-chart-mode]')
                        .forEach(item => {
                            const active = item === button;

                            item.classList.toggle('is-active', active);

                            item.setAttribute(
                                'aria-pressed',
                                active ? 'true' : 'false'
                            );
                        });

                    scheduleRender();
                });
            });

        document.querySelectorAll('[data-sales-tab="products"]')
            .forEach(button => {
                button.addEventListener('click', scheduleRender);
            });

        window.salesProductChart = {
            update: function (data) {
                products = data || {};
                scheduleRender();
            }
        };

        scheduleRender();
    }

    if (document.readyState === 'loading') {
        document.addEventListener(
            'DOMContentLoaded',
            initProductChart
        );
    } else {
        initProductChart();
    }
})();