using Dapper;
using Microsoft.Data.SqlClient;
using Microsoft.Extensions.Configuration;
using Microsoft.Extensions.Logging;
using System;
using System.Threading.Tasks;

namespace pachin_agent.Services
{
    public class ProductSyncService
    {
        private readonly IConfiguration _config;
        private readonly ILogger<ProductSyncService> _logger;
        private readonly int _defaultNodeId;

        // Removed CentralApiService dependency as reporting is moved up
        public ProductSyncService(IConfiguration config, ILogger<ProductSyncService> logger)
        {
            _config = config;
            _logger = logger;
            _defaultNodeId = _config.GetValue<int>("ApiSettings:DefaultNodeId");
            if (_defaultNodeId == 0) _defaultNodeId = 100;
        }

        // Changed return type to int? (returns Local ItemCode on success, null on failure)
        // Throws exception on failure so caller knows it failed.
        public async Task<int> SyncProductToLocal(ProductSyncRequest request)
        {
            _logger.LogInformation("SyncProductToLocal called for SKU: {Sku}", request.Sku);

            if (!string.IsNullOrEmpty(request.FullName))
            {
                request.FullName = request.FullName.Replace("ی", "ي");
            }
            string safeName = request.FullName;
            if (safeName.Length > 50) safeName = safeName.Substring(0, 50);

            var connectionString = _config.GetConnectionString("DefaultConnection");
            using var connection = new SqlConnection(connectionString);
            await connection.OpenAsync();
            
            int localItemCode;

            using (var transaction = connection.BeginTransaction())
            {
                try
                {
                    var existingKala = await connection.QuerySingleOrDefaultAsync<dynamic>(
                        "SELECT code FROM kala WHERE ucode = @UCode",
                        new { UCode = request.Sku },
                        transaction: transaction
                    );

                    if (existingKala != null)
                    {
                        localItemCode = existingKala.code;
                        _logger.LogInformation("Product exists. Updating code: {Code}", localItemCode);

                        await connection.ExecuteAsync("UPDATE kala SET name = @Name, rozkhar = @PurchasePrice, rozphor = @SellingPrice WHERE code = @Code", new
                        {
                            Name = safeName,
                            PurchasePrice = request.PurchasePrice,
                            SellingPrice = request.BaseSellingPrice,
                            Code = localItemCode
                        }, transaction: transaction);
                    }
                    else
                    {
                        var lastKalaCode = await connection.QuerySingleOrDefaultAsync<int?>("SELECT MAX(code) FROM kala", transaction: transaction) ?? 0;
                        localItemCode = lastKalaCode + 1;
                        var totalStock = request.Stock + request.SecondaryStock;
                        
                        _logger.LogInformation("New product. Assigning code: {Code}", localItemCode);

                        string insertKalasaSql = @"
                            INSERT INTO kalasa (name, code, attrcode, mojodi, rozkhar, rozphor, anbar, ucode, vahed, ghr)
                            VALUES (@Name, @Code, 1, @TotalStock, @PurchasePrice, @SellingPrice, @Anbar, @UCode, 'جفت', 0);";
                        
                        await connection.ExecuteAsync(insertKalasaSql, new
                        {
                            Name = safeName,
                            Code = localItemCode,
                            TotalStock = totalStock,
                            PurchasePrice = request.PurchasePrice,
                            SellingPrice = request.BaseSellingPrice,
                            Anbar = request.DefaultAccountingWarehouseId ?? 1,
                            UCode = request.Sku
                        }, transaction: transaction);

                        var kalaParams = new DynamicParameters();
                        kalaParams.Add("@code", localItemCode);
                        kalaParams.Add("@name", safeName);
                        kalaParams.Add("@ucode", request.Sku);
                        kalaParams.Add("@aval", totalStock);
                        kalaParams.Add("@mojodi", totalStock);
                        kalaParams.Add("@mojpish", totalStock);
                        kalaParams.Add("@rozkhar", request.PurchasePrice);
                        kalaParams.Add("@rozphor", request.BaseSellingPrice);
                        kalaParams.Add("@avalgh", request.PurchasePrice);
                        kalaParams.Add("@anbar", request.DefaultAccountingWarehouseId ?? 1);
                        kalaParams.Add("@node", _defaultNodeId);
                        kalaParams.Add("@crdate", DateTime.Now.ToString("yyyy/MM/dd"));
                        kalaParams.Add("@vahed", "جفت");
                        kalaParams.Add("@attrname", "تجاري");
                        kalaParams.Add("@attrcode", 1);
                        kalaParams.Add("@titr", safeName);
                        kalaParams.Add("@titr1", safeName);
                        kalaParams.Add("@Sh", "");
                        kalaParams.Add("@Sef", 0);
                        kalaParams.Add("@Aval2", 0);
                        kalaParams.Add("@Mojodi2", 0);
                        kalaParams.Add("@Zarib", 0); 
                        kalaParams.Add("@Takhdar", 0);
                        kalaParams.Add("@Takhmab", 0);
                        kalaParams.Add("@Takhdarv", 0);
                        kalaParams.Add("@Takhdark", 0);
                        kalaParams.Add("@Rozphor2", 0);
                        kalaParams.Add("@Rozphor3", 0);
                        kalaParams.Add("@Rozphor4", 0);
                        kalaParams.Add("@Rozphor5", 0);
                        kalaParams.Add("@Masraf", 0);
                        kalaParams.Add("@Sefm", 0);
                        kalaParams.Add("@Exproz", 0);
                        kalaParams.Add("@Expmah", 0);
                        kalaParams.Add("@Expsal", 0);
                        kalaParams.Add("@Exptarikh", 0);
                        kalaParams.Add("@Project", 0);
                        kalaParams.Add("@Ghr", 0);
                        kalaParams.Add("@Mojpish2", 0);
                        kalaParams.Add("@maliat", 0);
                        kalaParams.Add("@takh21", 0);
                        kalaParams.Add("@takh22", 0);
                        kalaParams.Add("@takh31", 0);
                        kalaParams.Add("@takh32", 0);
                        kalaParams.Add("@ucode2", "");
                        kalaParams.Add("@takhdark2", 0);
                        kalaParams.Add("@takhdark3", 0);
                        kalaParams.Add("@takhdark4", 0);
                        kalaParams.Add("@takhdark5", 0);
                        kalaParams.Add("@takhdark6", 0);
                        kalaParams.Add("@vahed2", "");
                        kalaParams.Add("@vazn", 0);
                        kalaParams.Add("@sefok", false);
                        kalaParams.Add("@serok", 0);
                        kalaParams.Add("@sefup", null);
                        kalaParams.Add("@nodechecked", 0);
                        kalaParams.Add("@bunch", null);
                        kalaParams.Add("@sefmojodi", null);
                        kalaParams.Add("@tozcode", 0);
                        kalaParams.Add("@arz", 1);
                        kalaParams.Add("@lep", "");
                        kalaParams.Add("@loc", "");
                        kalaParams.Add("@arzzarib", 1);
                        kalaParams.Add("@tamircode", 0);
                        kalaParams.Add("@visloc", 0);
                        kalaParams.Add("@keyw", "");
                        kalaParams.Add("@keyghr", "");
                        kalaParams.Add("@hesab", 0);
                        kalaParams.Add("@bid", 0);
                        kalaParams.Add("@zarib2", 0);
                        kalaParams.Add("@bool1", false);
                        kalaParams.Add("@wcode", "");
                        kalaParams.Add("@wcode2", "");
                        kalaParams.Add("@mal1", 0);
                        kalaParams.Add("@mal2", 0);
                        kalaParams.Add("@rozphort", 0);
                        kalaParams.Add("@dumbit1", false);
                        kalaParams.Add("@lep1", null);
                        kalaParams.Add("@lepnode", 0);
                        kalaParams.Add("@yekta", "");
                        kalaParams.Add("@vahedcode", 1643);
                        kalaParams.Add("@woostart", "");
                        kalaParams.Add("@wooroz", 0);
                        kalaParams.Add("@woostart2", "");
                        kalaParams.Add("@wooroz2", 0);
                        kalaParams.Add("@ghr1", 0);
                        kalaParams.Add("@ghr2", 0);
                        kalaParams.Add("@tagcode", 0);
                        kalaParams.Add("@sendmarkaz", false);
                        kalaParams.Add("@print1", "");
                        kalaParams.Add("@takh41", 0);
                        kalaParams.Add("@takh42", 0);
                        kalaParams.Add("@takh51", 0);
                        kalaParams.Add("@takh52", 0);
                        kalaParams.Add("@dumsh", "");

                        string insertKalaSql = @"
                            INSERT INTO kala (code,name,ucode,aval,mojodi,mojpish,rozkhar,rozphor,ghr,vahed,attrname,attrcode,anbar,node,titr,titr1,sh,sef,aval2,mojodi2,zarib,takhdar,takhmab,takhdarv,takhdark,rozphor2,rozphor3,rozphor4,rozphor5,masraf,sefm,exproz,expmah,expsal,project,mojpish2,exptarikh,maliat,takh21,takh22,takh31,takh32,takhdark2,takhdark3,takhdark4,takhdark5,takhdark6,vahed2,vazn,sefok,nodechecked,arz,arzzarib,lep,serok,tozcode,loc,ucode2,tamircode,keyw,keyghr,hesab,bid,zarib2,bool1,wcode,wcode2,mal2,mal1,rozphort,dumbit1,lep1,lepnode,crdate,yekta,vahedcode,woostart,wooroz,woostart2,wooroz2,ghr1,ghr2,tagcode,sendmarkaz,print1,takh41,takh42,takh51,takh52,dumsh,avalgh)
                            VALUES (@code,@name,@ucode,@aval,@mojodi,@mojpish,@rozkhar,@rozphor,@ghr,@vahed,@attrname,@attrcode,@anbar,@node,@titr,@titr1,@Sh,@Sef,@Aval2,@Mojodi2,@Zarib,@Takhdar,@Takhmab,@Takhdarv,@Takhdark,@Rozphor2,@Rozphor3,@Rozphor4,@Rozphor5,@Masraf,@Sefm,@Exproz,@Expmah,@Expsal,@Project,@Mojpish2,@Exptarikh,@maliat,@takh21,@takh22,@takh31,@takh32,@takhdark2,@takhdark3,@takhdark4,@takhdark5,@takhdark6,@vahed2,@vazn,@sefok,@nodechecked,@arz,@arzzarib,@lep,@serok,@tozcode,@loc,@ucode2,@tamircode,@keyw,@keyghr,@hesab,@bid,@zarib2,@bool1,@wcode,@wcode2,@mal2,@mal1,@rozphort,@dumbit1,@lep1,@lepnode,@crdate,@yekta,@vahedcode,@woostart,@wooroz,@woostart2,@wooroz2,@ghr1,@ghr2,@tagcode,@sendmarkaz,@print1,@takh41,@takh42,@takh51,@takh52,@dumsh,@avalgh)";
                        
                        await connection.ExecuteAsync(insertKalaSql, kalaParams, transaction: transaction);

                        string insertAnbar1Sql = @"
                            INSERT INTO anbar1 (anbcode, kalcode, mojodi, aval, node)
                            VALUES (@AnbCode, @KalCode, @Mojodi, @Aval, @Node);";
                        
                        await connection.ExecuteAsync(insertAnbar1Sql, new
                        {
                            AnbCode = request.DefaultAccountingWarehouseId ?? 1,
                            KalCode = localItemCode,
                            Mojodi = request.Stock,
                            Aval = request.Stock,
                            Node = _defaultNodeId
                        }, transaction: transaction);

                        if (request.SecondaryStock > 0 && request.SecondaryAccountingWarehouseId.HasValue)
                        {
                            await connection.ExecuteAsync(insertAnbar1Sql, new
                            {
                                AnbCode = request.SecondaryAccountingWarehouseId.Value,
                                KalCode = localItemCode,
                                Mojodi = request.SecondaryStock,
                                Aval = request.SecondaryStock,
                                Node = _defaultNodeId
                            }, transaction: transaction);
                        }
                    }

                    transaction.Commit();
                    return localItemCode; // Return the code on success
                }
                catch (Exception ex)
                { 
                    transaction.Rollback();
                    _logger.LogError(ex, "Error saving product {Sku} to local database.", request.Sku);
                    throw; // Re-throw to caller
                }
            }
        }
    }
}