function addAutocomplete (idInput, idSpan, idHiddenField, url, min){
/*
* Crée un champs de saisie autocompletion sur l'input d'id "idinput" et
*   affiche le code dans le span idspan
*   remplit le champ hidden avec l'id dans idhidden
*/

    if (! min) {
       var min = 2;
    }
    var cache = {};
    $( "#"+idInput ).autocomplete({
    minLength: min,
    source: function( request, response ) {
        var term = request.term;
        var requestUrl = typeof url === "function" ? url() : url;
        var cacheKey = requestUrl + "|" + term;
        if ( cacheKey in cache ) {
        response( cache[ cacheKey ] );
        return;
        }
        $.getJSON( requestUrl, request, function( data, status, xhr ) {
        cache[ cacheKey ] = data;
        response( data );
        });
    },
    select: function( event, ui ) {
        $("#"+idHiddenField).val(ui.item.id);
        $("#"+idSpan).text(ui.item.id);

    }
    });
}

function addSelectOption(idInput,url,id_select){

    $("#"+idInput).empty();
    $.getJSON( url, function( data) {

       $.each(data, function( item ) {
           $("#"+idInput).append("<option value='"+data[item].id+"'>"+htmlEscape(data[item].label)+"</option>");
           $("#"+idInput).val(id_select);
       });
       });
    }
function htmlEscape(str) {
return String(str)
        .replace(/&/g, '&amp;')
        .replace(/"/g, '&quot;')
        .replace(/'/g, '&#39;')
        .replace(/</g, '&lt;')
        .replace(/>/g, '&gt;');
}
