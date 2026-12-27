const div = d3.select("body").append("div")
        .attr("class", "tooltip")         
        .style("opacity", 0);

    function hbarchart (mydivname, mymargin, data, getLabel, getValue, title = "Barchart") {
        const margin = mymargin;
        width = 600 - margin.left - margin.right,
        height = Math.max(data.length*20, 250) - margin.top - margin.bottom;

        const y = d3.scaleBand()
               .range([ 0, height])
               .padding(0.1);

        const x = d3.scaleLinear()
            .range([ 0, width]);
    
        const svg = d3.select("#"+mydivname).append("svg")
            .attr("id", "svg")
            .attr("width", width + margin.left + margin.right)
            .attr("height", height + margin.top + margin.bottom)
            .append("g")
            .attr("transform", "translate(" + margin.left + "," + margin.top + ")");
         data.forEach(d => d.value = +getValue(d));
            // Mise en relation du scale avec les données
            y.domain(data.map(d => getLabel(d)));
            x.domain([0, d3.max(data, d => d.value)]);

            // Ajout de l'axe X au SVG
            // Déplacement de l'axe horizontal et du futur texte (via la fonction translate) au bas du SVG
            // Selection des noeuds text, positionnement puis rotation
            svg.append("g")
                .attr("transform", "translate(0," + height + ")")
                .call(d3.axisBottom(x).tickSize(0))
                .selectAll("text")	
                    .style("text-anchor", "end")
                    .attr("dx", "-.8em")
                    .attr("dy", ".15em")
                    .attr("transform", "rotate(-65)");

            // Ajout de l'axe Y au SVG avec 6 éléments de légende en utilisant la fonction ticks (sinon D3JS en place autant qu'il peut).
            svg.append("g")
                .call(d3.axisLeft(y));

           // ajout des bar
            svg.selectAll(".bar")
                .data(data)
            .enter().append("rect")
                .attr("class", "bar")
                .attr("y", d => y(getLabel(d)))
                .attr("height", y.bandwidth())
                .attr("x", x(0))
                .attr("width", d => x(d.value))
                .attr("fill", "#8F1204" )
                .attr("fill-opacity","0.5")
                //.attr("stroke", "#8F1204")
                //.attr("stroke-linecap", "round")
                //.attr("stroke-width", y.bandwidth() / 3)
                .on('mouseenter', function (actual, i) {
                    d3.select(this).attr('opacity', 0.5)
                })
                .on('mouseleave', function (actual, i) {
                    d3.select(this).attr('opacity', 1)
                })
                .on("mouseover", function(event, d) {
                    div.transition()        
                        .duration(200)      
                        .style("opacity", .9);
                    const [x, y] = d3.pointer(event);
                    div.html(getLabel(d) + "<br>" + d.value)
                        .style("left", (event.pageX) + "px")     
                        .style("top", (event.pageY) + "px");
                })
                .on("mouseout", function(d) {
                    div.transition()
                        .duration(500)
                        .style("opacity", 0);
                });
            svg.selectAll(".txthint").append("g").data(data).enter()
                        .append("text")
                        .attr("class", "txthint")
                        .attr("x",  d => (x(0) + x(d.value) + 5))
                        .attr("y", d => (y(getLabel(d)) + y.bandwidth() - 2))
                        .attr("font-size", 0.9*y.bandwidth())
                        .text(d => d.value);
            // ajout du titre
            svg.append("text")
                .attr("x", (width / 2))             
                .attr("y", 0 - (margin.top / 2))
                .attr("text-anchor", "middle")  
                .style("font-size", "16px")
                .text(title);
             
    }
    
    function vbarchart (mydivname, mymargin, data, getLabel, getValue, title = "Barchart") {
        const margin = mymargin;
        width = Math.max(data.length*20, 400) - margin.left - margin.right,
        height = 400 - margin.top - margin.bottom;

        const x = d3.scaleBand()
               .range([ 0, width])
               .padding(0.1);

        const y = d3.scaleLinear()
            .range([ height, 0]);
    
        const svg = d3.select("#"+mydivname).append("svg")
            .attr("id", "svg")
            .attr("width", width + margin.left + margin.right)
            .attr("height", height + margin.top + margin.bottom)
            .append("g")
            .attr("transform", "translate(" + margin.left + "," + margin.top + ")");
         data.forEach(d => d.value = +getValue(d));
            // Mise en relation du scale avec les données
            x.domain(data.map(d => getLabel(d)));
            y.domain([0, d3.max(data, d => d.value)]);

            // Ajout de l'axe X au SVG
            // Déplacement de l'axe horizontal et du futur texte (via la fonction translate) au bas du SVG
            // Selection des noeuds text, positionnement puis rotation
            svg.append("g")
                .attr("transform", "translate(0," + height + ")")
                .call(d3.axisBottom(x).tickSize(0))
                .selectAll("text")	
                    .style("text-anchor", "end")
                    .attr("dx", "-.8em")
                    .attr("dy", ".15em")
                    .attr("transform", "rotate(-65)");

            // Ajout de l'axe Y au SVG avec 6 éléments de légende en utilisant la fonction ticks (sinon D3JS en place autant qu'il peut).
            svg.append("g")
                .call(d3.axisLeft(y).ticks(6));

           // ajout des bar
            svg.selectAll(".bar")
                .data(data)
            .enter().append("rect")
                .attr("class", "bar")
                .attr("x", d => x(getLabel(d)))
                .attr("width", x.bandwidth())
                .attr("y", d => y(d.value))
                .attr("height", d => height - y(d.value))
                .attr("fill", "#8F1204" )
                .attr("fill-opacity","0.5")
                //.attr("stroke", "#8F1204")
                //.attr("stroke-linecap", "round")
                //.attr("stroke-width", y.bandwidth() / 3)
                .on('mouseenter', function (actual, i) {
                    d3.select(this).attr('opacity', 0.5)
                })
                .on('mouseleave', function (actual, i) {
                    d3.select(this).attr('opacity', 1)
                })
                .on("mouseover", function(event, d) {
                    div.transition()        
                        .duration(200)      
                        .style("opacity", .9);
                    const [x, y] = d3.pointer(event);
                    div.html(getLabel(d) + "<br>" + d.value)
                        .style("left", (event.pageX) + "px")     
                        .style("top", (event.pageY) + "px");
                })
                .on("mouseout", function(d) {
                    div.transition()
                        .duration(500)
                        .style("opacity", 0);
                });
            svg.selectAll(".txthint").append("g").data(data).enter()
                        .append("text")
                        .attr("class", "txthint")
                        .attr("y",  d =>  y(d.value) - 5)
                        .attr("x", d => x(getLabel(d)) + x.bandwidth()/ 3.0)
                        .attr("font-size", Math.min(0.9*x.bandwidth(),12))
                        .text(d => d.value);
            // ajout du titre
            svg.append("text")
                .attr("x", (width / 2))             
                .attr("y", 0 - (margin.top / 2))
                .attr("text-anchor", "middle")  
                .style("font-size", "16px")
                .text(title);
             
    }

    function groupedVbarchart(mydivname, mymargin, data, getLabel, series, title = "Barchart") {
        const margin = mymargin;
        const width = Math.max(data.length * 45, 400) - margin.left - margin.right;
        const height = 300 - margin.top - margin.bottom;
        const x = d3.scaleBand().range([0, width]).padding(0.15);
        const xSeries = d3.scaleBand().padding(0.08);
        const y = d3.scaleLinear().range([height, 0]);
        const svg = d3.select("#" + mydivname).append("svg")
            .attr("width", width + margin.left + margin.right)
            .attr("height", height + margin.top + margin.bottom)
            .append("g")
            .attr("transform", "translate(" + margin.left + "," + margin.top + ")");

        x.domain(data.map(d => getLabel(d)));
        xSeries.domain(series.map(s => s.key)).range([0, x.bandwidth()]);
        const maxValue = d3.max(data, d => d3.max(series, s => Number(d[s.key]) || 0)) || 0;
        y.domain([0, maxValue === 0 ? 1 : maxValue]).nice();

        svg.append("g")
            .attr("transform", "translate(0," + height + ")")
            .call(d3.axisBottom(x))
            .selectAll("text")
            .style("text-anchor", "end")
            .attr("dx", "-.8em")
            .attr("dy", ".15em")
            .attr("transform", "rotate(-45)");
        svg.append("g").call(d3.axisLeft(y).ticks(6));

        const groups = svg.selectAll(".bar-group")
            .data(data)
            .enter().append("g")
            .attr("transform", d => "translate(" + x(getLabel(d)) + ",0)");
        groups.selectAll("rect")
            .data(d => series.map(s => ({
                key: s.key,
                label: s.label,
                color: s.color,
                value: Number(d[s.key]) || 0,
                category: getLabel(d)
            })))
            .enter().append("rect")
            .attr("x", d => xSeries(d.key))
            .attr("width", xSeries.bandwidth())
            .attr("y", d => y(d.value))
            .attr("height", d => height - y(d.value))
            .attr("fill", d => d.color)
            .attr("fill-opacity", 0.75)
            .on("mouseover", function(event, d) {
                div.transition().duration(200).style("opacity", .9);
                div.html(d.category + "<br>" + d.label + " : " + d.value)
                    .style("left", event.pageX + "px")
                    .style("top", event.pageY + "px");
            })
            .on("mouseout", function() {
                div.transition().duration(500).style("opacity", 0);
            });

        groups.selectAll(".bar-value")
            .data(d => series.map(s => ({
                key: s.key,
                value: Number(d[s.key]) || 0
            })))
            .enter().append("text")
            .filter(d => d.value > 0)
            .attr("class", "bar-value")
            .attr("x", d => xSeries(d.key) + xSeries.bandwidth() / 2)
            .attr("y", d => y(d.value) - 3)
            .attr("text-anchor", "middle")
            .attr("font-size", 9)
            .text(d => d.value);

        svg.append("text")
            .attr("x", width / 2)
            .attr("y", -margin.top + 15)
            .attr("text-anchor", "middle")
            .style("font-size", "16px")
            .text(title);
        const legend = svg.append("g").attr("transform", "translate(0,-15)");
        series.forEach((s, index) => {
            const item = legend.append("g").attr("transform", "translate(" + index * 130 + ",0)");
            item.append("rect").attr("width", 12).attr("height", 12).attr("y", -10).attr("fill", s.color);
            item.append("text").attr("x", 17).attr("y", 0).attr("font-size", 11).text(s.label);
        });
    }