<?php
	use WP_Arvan\CDN\Reports;
    use WP_Arvan\Helper;
    use WP_Arvan\API\HTTP\Request_Arvan;

    $page_url = esc_url(admin_url('admin.php?page=' . ACCDN_SLUG . '-analytics'));

    $report_pages = [
        'traffics'  => __('Traffics Report', 'arvancloud-cdn'),
        'visitors'  => __('Users Report', 'arvancloud-cdn'),
        'requests'  => __('Requests', 'arvancloud-cdn'),
    ];

    $time_periods = [
        '3h'    => sprintf( __('%s Hours Ago', 'arvancloud-cdn'), 3),
        '6h'    => sprintf( __('%s Hours Ago', 'arvancloud-cdn'), 6),
        '12h'   => sprintf( __('%s Hours Ago', 'arvancloud-cdn'), 12),
        '24h'   => sprintf( __('%s Hours Ago', 'arvancloud-cdn'), 24),
        '7d'    => sprintf( __('%s Week Ago', 'arvancloud-cdn'), 1),
        '30d'    => sprintf( __('%s Month Ago', 'arvancloud-cdn'), 1),
    ];

    $tab           = isset($_GET['tab']) ? sanitize_text_field($_GET['tab']) : strtolower(array_key_first($report_pages));
    $time_period   = isset($_GET['period']) ? sanitize_text_field($_GET['period']) : '3h';
    $time_period_t = $time_periods[$time_period] ?? $time_period;
    $tab_t         = $report_pages[$tab] ?? $tab;
    $report        = new Reports( 'traffics/saved', $time_period, 'doughnut' );
    $sum           = array_sum(array_column($report->table_of_labels,'value'));
?>
<div class="wrap ar-wrap">
    <?php require_once(ACCDN_PLUGIN_ROOT . 'admin/views/components/header.php') ?>

    <div class="cdn-report-header">
        <div class="arvan-wrapper-card">
            <div class="ar-reports">
                <header class="reports-header mb-24">
                    <h1 class="reports-title"><?php esc_html_e('Reports', 'arvancloud-cdn') ?></h1>
                    <div class="reports-filter">
                        <a href="<?php echo $page_url; ?>&period=3h"><span class="reports-filter__item<?php echo $time_period=='3h'?' active':'' ?>"><?php esc_html_e('3 Hours', 'arvancloud-cdn') ?></span></a>
                        <a href="<?php echo $page_url; ?>&period=6h"><span class="reports-filter__item<?php echo $time_period=='6h'?' active':'' ?>"><?php esc_html_e('6 Hours', 'arvancloud-cdn') ?></span></a>
                        <a href="<?php echo $page_url; ?>&period=12h"><span class="reports-filter__item<?php echo $time_period=='12h'?' active':'' ?>"><?php esc_html_e('12 Hours', 'arvancloud-cdn') ?></span></a>
                        <a href="<?php echo $page_url; ?>&period=24h"><span class="reports-filter__item<?php echo $time_period=='24h'?' active':'' ?>"><?php esc_html_e('24 Hours', 'arvancloud-cdn') ?></span></a>
                        <a href="<?php echo $page_url; ?>&period=7d"><span class="reports-filter__item<?php echo $time_period=='7d'?' active':'' ?>"><?php esc_html_e('1 Week', 'arvancloud-cdn') ?></span></a>
                        <a href="<?php echo $page_url; ?>&period=30d"><span class="reports-filter__item<?php echo $time_period=='30d'?' active':'' ?>"><?php esc_html_e('1 Month', 'arvancloud-cdn') ?></span></a>
                    </div>
                </header>
                <div class="reports-row">
                    <div class="reports-col reports-col-6 mb-16">
                        <div class="ar-card p-24 traffic-saved">
                            <h2><?php esc_html_e( 'Saved Traffic', 'arvancloud-cdn' );?></h2>
                            <div class="report-chart-wrap">
                                <canvas id="<?php echo $report->chart_ID; ?>"></canvas>
                            </div>
                            <footer>
                                <div class="report-info">
                                    <span class="report-info__label"><?php esc_html_e('Saved Traffic by ArvanCloud:', 'arvancloud-cdn') ?></span>
                                    <span class="report-info__badge report-info__badge--green"><bdi><?php echo Helper::digits_enToFa(Helper::size_convertor( $report->table_of_labels[1]['value'],false)); ?></bdi></span>
                                </div>
                                <div class="report-info">
                                    <span class="report-info__label"><?php esc_html_e('Total Traffic:', 'arvancloud-cdn') ?></span>
                                    <span class="report-info__badge report-info__badge--gray"><bdi><?php echo Helper::digits_enToFa(Helper::size_convertor( $sum ,false)); ?></bdi></span>
                                </div>
                            </footer>
                            <?php
                            $report->print_chart_script();
                            $report = new Reports( 'traffics/request', $time_period, 'doughnut' );
                            $sum    = array_sum(array_column($report->table_of_labels,'value'));
                            ?>
                        </div>
                    </div>
                    <div class="reports-col reports-col-6 mb-16">
                        <div class="ar-card p-24 request-saved">
                            <h2><?php esc_html_e( 'Saved Request', 'arvancloud-cdn' ); ?></h2>
                            <div class="report-chart-wrap">
                                <canvas id="<?php echo $report->chart_ID; ?>"></canvas>
                            </div>
                            <footer>
                                <div class="report-info">
                                    <span class="report-info__label"><?php esc_html_e('Saved Requests by ArvanCloud:', 'arvancloud-cdn') ?></span>
                                    <span class="report-info__badge report-info__badge--green"><bdi><?php echo Helper::digits_enToFa(Helper::size_convertor( $report->table_of_labels[1]['value'],false)); ?></bdi></span>
                                </div>
                                <div class="report-info">
                                    <span class="report-info__label"><?php esc_html_e('Total Requests:', 'arvancloud-cdn') ?></span>
                                    <span class="report-info__badge report-info__badge--gray"><bdi><?php echo Helper::digits_enToFa(Helper::size_convertor( $sum ,false)); ?></bdi></span>
                                </div>
                            </footer>
                            <?php
                            	$report->print_chart_script();
                                $report = new Reports( 'traffics', $time_period, 'line' );
                            ?>
                        </div>
                    </div>
                    <div class="reports-col reports-col-12 mb-16">
                        <div class="ar-card p-24">
                            <h2><?php esc_html_e('Traffic Report', 'arvancloud-cdn') ?></h2>
                            <canvas id="<?php echo $report->chart_ID; ?>"></canvas>
                            <script type="text/javascript">
    const traffic_analysis = document.getElementById('<?php echo $report->chart_ID; ?>');

    const gradient_red = traffic_analysis.getContext("2d").createLinearGradient(0, 0, 0, 521);
    gradient_red.addColorStop(0, 'rgba(252, 87, 87, 1)');   
    gradient_red.addColorStop(1, 'rgba(252, 87, 87, 0)');

    const gradient_orange = traffic_analysis.getContext("2d").createLinearGradient(0, 0, 0, 521);
    gradient_orange.addColorStop(0, 'rgba(249, 165, 64, 1)');   
    gradient_orange.addColorStop(1, 'rgba(249, 165, 64, 0)');

    const gradient_green = traffic_analysis.getContext("2d").createLinearGradient(0, 0, 0, 521);
    gradient_green.addColorStop(0, 'rgba(0, 186, 186, 1)');   
    gradient_green.addColorStop(1, 'rgba(0, 186, 186, 0)');

    const data = {
      labels: <?php echo json_encode($report->labels); ?>,
      datasets: [
        {
          label: 'Total',
          data: <?php echo json_encode($report->report_data['series'][0]['data']); ?>,
          borderColor: '#EE5353',
          backgroundColor: gradient_red,
          fill: true
        },
        {
          label: 'Saved',
          data: <?php echo json_encode($report->report_data['series'][1]['data']); ?>,
          borderColor: '#00BABA',
          backgroundColor: gradient_green,
          fill: true
        },
        {
          label: 'Baypass',
          data: <?php echo json_encode($report->report_data['series'][2]['data']); ?>,
          borderColor: '#EDA232',
          backgroundColor: gradient_orange,
          fill: true
        },
      ]
    };

    new Chart(traffic_analysis, {
      type: 'line',
      data: data,
      options: {
        plugins: {
          legend: {
            position: 'bottom',
            reverse: true,
            labels: {
              usePointStyle: true,
              padding: 24,
              color: '#465a71',
            },
          },
          tooltip: {
            displayColors: false,
            borderColor: '#00baba',
            backgroundColor: '#fff',
            bodyColor: '#253343',
            borderWidth: 1,
            usePointStyle: true,
            cornerRadius: 12,
            caretSize: 12,
            padding: 8,
            titleMarginBottom: 0,
            titleSpacing: 0,
            titleColor: '#253343',
          },
        },
        interaction: {
          mode: 'index',
          axis: 'x',
          intersect: false
        },
        scales: {
          y: {
            ticks: {
              display: false,
            }
          },
          x: {
            grid: {
              display: false,
            }
          }
        }
      },
      plugins: [{
        afterDraw: chart => {
          if (chart.tooltip?._active?.length) {
            let x = chart.tooltip._active[0].element.x;
            let yAxis = chart.scales.y;
            let ctx = chart.ctx;
            ctx.save();
            ctx.beginPath();
            ctx.moveTo(x, yAxis.top);
            ctx.lineTo(x, yAxis.bottom);
            ctx.lineWidth = 1;
            ctx.strokeStyle = '#00baba';
            ctx.stroke();
            ctx.restore();
          }
        }
      }],
    });
                            </script>
                            <?php
                                $report = new Reports( 'visitors', $time_period, 'line' );
                            ?>
                        </div>
                    </div>
                    <div class="reports-col reports-col-12 mb-48">
                        <div class="ar-card p-24">
                            <h2><?php esc_html_e('Users Report', 'arvancloud-cdn') ?></h2>
                            <canvas id="<?php echo $report->chart_ID; ?>"></canvas>
                            <script type="text/javascript">

                            const users_analysis = document.getElementById('<?php echo $report->chart_ID; ?>');
                            
                                new Chart(users_analysis, {
                                  type: 'line',
                                  data: {
                                    labels: <?php echo json_encode($report->labels); ?>,
                                    datasets: [
                                      {
                                        label: '<?php esc_html_e('Users', 'arvancloud-cdn') ?>',
                                        data: <?php echo json_encode($report->report_data['series'][0]['data']); ?>,
                                        borderColor: '#eda232',
                                        backgroundColor: gradient_orange,
                                        fill: true
                                      },
                                    ]
                                  },
                                  options: {
                                    plugins: {
                                      legend: {
                                        position: 'bottom',
                                        labels: {
                                          usePointStyle: true,
                                          padding: 24,
                                          color: '#465a71',
                                        },
                                      },
                                      tooltip: {
                                        displayColors: false,
                                        borderColor: '#eda232',
                                        backgroundColor: '#fff',
                                        bodyColor: '#253343',
                                        borderWidth: 1,
                                        usePointStyle: true,
                                        cornerRadius: 12,
                                        caretSize: 12,
                                        padding: 8,
                                        titleMarginBottom: 0,
                                        titleSpacing: 0,
                                        titleColor: '#253343',
                                      },
                                    },
                                    interaction: {
                                      mode: 'index',
                                      axis: 'x',
                                      intersect: false
                                    },
                                    scales: {
                                      y: {
                                        ticks: {
                                          display: false,
                                        }
                                      },
                                      x: {
                                        grid: {
                                          display: false,
                                        }
                                      }
                                    }
                                  },
                                  plugins: [{
                                    afterDraw: chart => {
                                      if (chart.tooltip?._active?.length) {
                                        let x = chart.tooltip._active[0].element.x;
                                        let yAxis = chart.scales.y;
                                        let ctx = chart.ctx;
                                        ctx.save();
                                        ctx.beginPath();
                                        ctx.moveTo(x, yAxis.top);
                                        ctx.lineTo(x, yAxis.bottom);
                                        ctx.lineWidth = 1;
                                        ctx.strokeStyle = '#eda232';
                                        ctx.stroke();
                                        ctx.restore();
                                      }
                                    }
                                  }],
                                });
                            </script>
                            <?php
                            	//$report->print_chart_script();
                                $report = new Reports( 'traffics/map', $time_period,'choropleth' );//dns-geo
                                $geoinfo= Request_Arvan::get("domains/cheftak.ir/reports/traffics/map?period=12h&group=none");
                            ?>
                        </div>
                    </div>
                </div>
            </div>
            <div class="ar-reports">
                <header class="reports-header mb-24">
                    <h1 class="reports-title"><?php esc_html_e('Location', 'arvancloud-cdn') ?></h1>
                    <div id="map" class="reports-filter">
                        <a href="<?php echo $page_url; ?>&period=3h#map"><span class="reports-filter__item<?php echo $time_period=='3h'?' active':'' ?>"><?php esc_html_e('3 Hours', 'arvancloud-cdn') ?></span></a>
                        <a href="<?php echo $page_url; ?>&period=6h#map"><span class="reports-filter__item"<?php echo $time_period=='6h'?' active':'' ?>><?php esc_html_e('6 Hours', 'arvancloud-cdn') ?></span></a>
                        <a href="<?php echo $page_url; ?>&period=9h#map"><span class="reports-filter__item<?php echo $time_period=='12h'?' active':'' ?>"><?php esc_html_e('12 Hours', 'arvancloud-cdn') ?></span></a>
                        <a href="<?php echo $page_url; ?>&period=12h#map"><span class="reports-filter__item<?php echo $time_period=='24h'?' active':'' ?>"><?php esc_html_e('24 Hours', 'arvancloud-cdn') ?></span></a>
                        <a href="<?php echo $page_url; ?>&period=7d#map"><span class="reports-filter__item<?php echo $time_period=='7d'?' active':'' ?>"><?php esc_html_e('1 Week', 'arvancloud-cdn') ?></span></a>
                        <a href="<?php echo $page_url; ?>&period=30d#map"><span class="reports-filter__item<?php echo $time_period=='30d'?' active':'' ?>"><?php esc_html_e('1 Month', 'arvancloud-cdn') ?></span></a>
                    </div>
                </header>
                <div class="reports-row">
                    <div class="reports-col reports-col-12 mb-24">
                        <div class="ar-card p-24">
                            <h2><?php esc_html_e('Users Traffics', 'arvancloud-cdn') ?></h2>
                            <canvas id="<?php echo $report->chart_ID; ?>"></canvas>
                            <?php
                            	//$report->print_chart_script();
                            ?>
                        </div>
                    </div>
                    <div class="reports-col reports-col-12">
                        <div>
                            <h2 class="mb-24"><?php esc_html_e('Countries List', 'arvancloud-cdn') ?></h2>
                            <div class="report-table mb-8">
                                <div class="report-table__row header-row">
                                    <div class="report-table__col number-col"><?php esc_html_e('Index', 'arvancloud-cdn') ?></div>
                                    <div class="report-table__col country-col"><?php esc_html_e('Country Name', 'arvancloud-cdn') ?></div>
                                    <div class="report-table__col traffic-col"><?php esc_html_e('Traffics', 'arvancloud-cdn') ?></div>
                                    <div class="report-table__col request-col"><?php esc_html_e('Requests', 'arvancloud-cdn') ?></div>
                                </div>
                                <?php

                                foreach($report->lists as $i=>$val){
                                    echo '
                                    <div class="report-table__row">
                                        <div class="report-table__col number-col">
                                            <span class="report-table__number">'.helper::digits_enToFa($i+1).'</span>
                                        </div>
                                        <div class="report-table__col country-col">'.$val['name'].'</div>
                                        <div class="report-table__col traffic-col">'.helper::digits_enToFa(helper::size_convertor($val['traffics'])).'</div>
                                        <div class="report-table__col request-col">'.helper::digits_enToFa($val['requests']).'</div>
                                    </div>';
                                }
                                ?>
                            </div>
                        </div>
                    </div>
                </div>
            </div>
        </div>
    </div>
    <br>
<script type="text/javascript">
var info  = JSON.parse('<?php echo json_encode($report->lists); ?>');
var count = {'Russian Federation':'Russia','Iran (Islamic Republic of)':'Iran','United Kingdom of Great Britain and Northern Ireland':'United Kingdom'};
var jinfo ={};
for(i=0;i<info.length;i++){
    if(count.hasOwnProperty(info[i].name))
        jinfo[count[info[i].name]] = info[i].requests;
    else
        jinfo[info[i].name]=info[i].requests;
}

function chart_country(val){

    if(jinfo.hasOwnProperty(val))
        return jinfo[val];
    else
        return 0;
}
    fetch('https://unpkg.com/world-atlas/countries-50m.json').then((r) => r.json()).then((data) => {
      const countries = ChartGeo.topojson.feature(data, data.objects.countries).features;

      new Chart(document.getElementById("<?php echo $report->chart_ID; ?>").getContext("2d"), {
        type: 'choropleth',
        data: {
          labels: countries.map((d) => d.properties.name),
          datasets: [{
            label: 'Countries',
            data: countries.map((d) => ({feature: d, value: chart_country(d.properties.name)})),
          }]
        },
        options: {
          showOutline: false,
          showGraticule: false,
          plugins: {
            legend: {
              display: false
            },
            tooltip: {
              displayColors: false,
              borderColor: '#00baba',
              backgroundColor: '#fff',
              bodyColor: '#253343',
              borderWidth: 1,
              usePointStyle: true,
              cornerRadius: 12,
              caretSize: 12,
              padding: 8,
              titleMarginBottom: 0,
              titleSpacing: 0,
              titleColor: '#253343',
              xAlign: 'center',
              yAlign: 'bottom',
            }
          },
          scales: {
            projection: {
              axis: 'x',
              projection: 'equalEarth'
            },
            color: {
              interpolate: (v) => {
                if (v < 0.1) {
                  return "#E9EDF5";
                } else if (v < 0.2) {
                  return "#E6F8F8";
                } else if (v < 0.3) {
                  return "#BFEEEE";
                } else if (v < 0.4) {
                  return "#99E3E3";
                } else if (v < 0.5) {
                  return "#40CDCD";
                } else if (v < 0.6) {
                  return "#00BABA";
                } else if (v < 0.7) {
                  return "#00A7A7";
                } else if (v < 0.8) {
                  return "#008C8C";
                } else if (v < 0.9) {
                  return "#007070";
                } else {
                  return "#005B5B";
                }
              },
              quantize: 50,
              legend: {
                position: "bottom-right",
                title: {
                  color: "red"
                }
              }

            }
          }
        }
      });
    });
</script>
    <?php require_once( ACCDN_PLUGIN_ROOT . 'admin/views/components/footer.php' ); ?>
</div>